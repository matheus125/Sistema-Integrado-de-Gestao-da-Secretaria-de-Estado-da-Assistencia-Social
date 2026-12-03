<?php

namespace Tests\Feature;

use App\Models\SystemSetting;
use App\Models\User;
use App\Services\ProductionReadiness;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProductionReadinessTest extends TestCase
{
    use RefreshDatabase;

    private const STRONG_VERIFY_TOKEN = '91af7c3e50bd2846c19e73a5f802dc4b6e15a9f37c24d80b';

    public function test_safe_fictitious_configuration_passes_security_checks(): void
    {
        $originalConnection = config('database.default');

        try {
            $this->configureSafeProductionValues();
            $checks = app(ProductionReadiness::class)->configurationChecks();
        } finally {
            config()->set('database.default', $originalConnection);
        }

        foreach (array_diff_key($checks, array_flip([
            'Frontend production build exists',
            'Protected environment file permissions',
        ])) as $label => $passed) {
            $this->assertTrue($passed, "Configuration check failed: {$label}");
        }
    }

    public function test_unsafe_keys_urls_database_cookies_and_secrets_are_rejected(): void
    {
        $originalConnection = config('database.default');

        try {
            config()->set([
                'app.env' => 'production',
                'app.debug' => false,
                'app.key' => 'base64:'.base64_encode(str_repeat('a', 32)),
                'app.url' => 'https://siges.example.org',
                'app.previous_keys' => ['short'],
                'cors.allowed_origins' => ['https://siges.example.org', 'http://localhost:9000'],
                'database.default' => 'mysql',
                'database.connections.mysql' => [
                    'driver' => 'mysql',
                    'host' => 'database.internal',
                    'database' => 'laravel',
                    'username' => 'root',
                    'password' => 'password',
                    'url' => 'mysql://root:password@database/laravel',
                    'strict' => false,
                    'options' => [],
                ],
                'session.driver' => 'file',
                'session.encrypt' => false,
                'session.secure' => false,
                'session.http_only' => false,
                'session.same_site' => 'none',
                'session.domain' => '.example.org',
                'hashing.bcrypt.rounds' => 8,
                'services.whatsapp.app_secret' => 'change-me',
            ]);
            $checks = app(ProductionReadiness::class)->configurationChecks();
        } finally {
            config()->set('database.default', $originalConnection);
        }

        foreach ([
            'Strong APP_KEY',
            'Valid APP_PREVIOUS_KEYS',
            'HTTPS production application URL',
            'CORS restricted to the application origin',
            'Dedicated database name',
            'Dedicated database user configured',
            'Strong database password configured',
            'DB_URL disabled to avoid credential override',
            'MySQL strict mode',
            'Local MySQL or TLS CA configured',
            'Database session storage',
            'Encrypted session payloads',
            'Secure session cookie',
            'HttpOnly session cookie',
            'Safe SameSite session cookie',
            'Host-only session cookie',
            'Bcrypt work factor at least 12',
            'Production SMTP configured',
            'Strong Meta App Secret',
        ] as $label) {
            $this->assertFalse($checks[$label], "Unsafe configuration passed: {$label}");
        }
    }

    public function test_database_grants_accept_only_crud_on_the_application_schema(): void
    {
        $readiness = app(ProductionReadiness::class);
        $safe = [
            'GRANT USAGE ON *.* TO `siges_app`@`127.0.0.1`',
            'GRANT SELECT, INSERT, UPDATE, DELETE ON `siges`.* TO `siges_app`@`127.0.0.1`',
        ];

        $this->assertTrue($readiness->databaseGrantsAreScoped($safe, 'siges'));
        $this->assertFalse($readiness->databaseGrantsAreScoped([
            'GRANT ALL PRIVILEGES ON *.* TO `siges_app`@`127.0.0.1`',
        ], 'siges'));
        $this->assertFalse($readiness->databaseGrantsAreScoped([
            'GRANT SELECT, INSERT, UPDATE, DELETE, DROP ON `siges`.* TO `siges_app`@`127.0.0.1`',
        ], 'siges'));
        $this->assertFalse($readiness->databaseGrantsAreScoped([
            'GRANT SELECT ON `other_schema`.* TO `siges_app`@`127.0.0.1`',
        ], 'siges'));
        $this->assertFalse($readiness->databaseGrantsAreScoped([
            'GRANT SELECT ON `siges`.* TO `siges_app`@`127.0.0.1` WITH GRANT OPTION',
        ], 'siges'));
    }

    public function test_database_checks_detect_default_password_and_plaintext_secret(): void
    {
        User::factory()->create([
            'email' => 'admin@siges.local',
            'password' => 'password',
        ]);
        $setting = SystemSetting::query()->create([
            'group' => 'whatsapp',
            'key' => 'whatsapp_business_verify_token',
            'label' => 'Verify Token',
            'type' => 'password',
            'value' => ['value' => self::STRONG_VERIFY_TOKEN],
            'is_secret' => true,
        ]);

        $unsafe = app(ProductionReadiness::class)->databaseChecks();
        $this->assertFalse($unsafe['No seeded default passwords']);
        $this->assertFalse($unsafe['All stored secrets encrypted and readable']);

        User::query()->where('email', 'admin@siges.local')->firstOrFail()->update([
            'password' => 'fake-unique-administrator-password',
        ]);
        $setting->setSecretValue(self::STRONG_VERIFY_TOKEN)->save();

        $safe = app(ProductionReadiness::class)->databaseChecks();
        $this->assertTrue($safe['No seeded default passwords']);
        $this->assertTrue($safe['All stored secrets encrypted and readable']);
        $this->assertTrue($safe['Strong WhatsApp webhook verify token']);

        $setting->forceFill(['encrypted_value' => 'corrupted-ciphertext'])->save();
        $corrupted = app(ProductionReadiness::class)->databaseChecks();
        $this->assertFalse($corrupted['All stored secrets encrypted and readable']);
        $this->assertFalse($corrupted['Strong WhatsApp webhook verify token']);
    }

    public function test_deployment_templates_do_not_contain_credentials_or_global_grants(): void
    {
        $environment = file_get_contents(base_path('deploy/production.env.example'));
        $sql = file_get_contents(base_path('deploy/mysql/siges-users.sql.example'));

        $this->assertIsString($environment);
        $this->assertStringContainsString('APP_ENV=production', $environment);
        $this->assertStringContainsString('APP_DEBUG=false', $environment);
        $this->assertStringContainsString('SESSION_ENCRYPT=true', $environment);
        $this->assertStringContainsString('SESSION_SECURE_COOKIE=true', $environment);
        $this->assertStringContainsString('SESSION_HTTP_ONLY=true', $environment);
        $this->assertStringContainsString('DB_USERNAME=siges_app', $environment);
        $this->assertMatchesRegularExpression('/^APP_KEY=$/m', $environment);
        $this->assertMatchesRegularExpression('/^DB_PASSWORD=$/m', $environment);
        $this->assertMatchesRegularExpression('/^WHATSAPP_BUSINESS_APP_SECRET=$/m', $environment);

        $this->assertIsString($sql);
        $this->assertStringContainsString("'siges_app'@'127.0.0.1' IDENTIFIED BY RANDOM PASSWORD", $sql);
        $this->assertStringContainsString('GRANT SELECT, INSERT, UPDATE, DELETE ON `siges`.*', $sql);
        $this->assertStringNotContainsString('GRANT ALL', $sql);
        $this->assertStringNotContainsString('WITH GRANT OPTION;', $sql);
        $this->assertDoesNotMatchRegularExpression("/IDENTIFIED BY '[^']+'/", $sql);
    }

    private function configureSafeProductionValues(): void
    {
        $appUrl = 'https://siges.producao.gov.br';

        config()->set([
            'app.env' => 'production',
            'app.debug' => false,
            'app.key' => 'base64:'.base64_encode(hash('sha256', 'fictitious-fix-032-app-key', true)),
            'app.previous_keys' => [],
            'app.url' => $appUrl,
            'cors.allowed_origins' => [$appUrl],
            'cors.allowed_origins_patterns' => [],
            'database.default' => 'mysql',
            'database.connections.mysql' => [
                'driver' => 'mysql',
                'host' => '127.0.0.1',
                'database' => 'siges',
                'username' => 'siges_app',
                'password' => 'fake-Database-Password-032!9f4a',
                'url' => null,
                'strict' => true,
                'options' => [],
            ],
            'session.driver' => 'database',
            'session.encrypt' => true,
            'session.secure' => true,
            'session.http_only' => true,
            'session.same_site' => 'lax',
            'session.domain' => null,
            'hashing.driver' => 'bcrypt',
            'hashing.bcrypt.rounds' => 12,
            'queue.default' => 'database',
            'queue.connections.database.retry_after' => 180,
            'notifications.timeout' => 120,
            'reports.exports.timeout' => 120,
            'mail.default' => 'smtp',
            'mail.mailers.smtp' => [
                'transport' => 'smtp',
                'scheme' => 'tls',
                'url' => null,
                'host' => 'smtp.producao.gov.br',
                'port' => 587,
            ],
            'mail.from.address' => 'suporte@producao.gov.br',
            'services.whatsapp.app_secret' => 'fake-meta-app-secret-032-9f4a7c2e8d1b',
        ]);
    }
}
