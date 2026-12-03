<?php

namespace App\Services;

use App\Models\SystemSetting;
use App\Models\User;
use App\Services\It\WhatsappVerifyToken;
use App\Services\Settings\SettingValue;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

final class ProductionReadiness
{
    /**
     * @return array<string, bool>
     */
    public function configurationChecks(): array
    {
        $mysql = config('database.connections.mysql', []);
        $appUrl = (string) config('app.url');

        return [
            'APP_ENV=production' => config('app.env') === 'production',
            'APP_DEBUG=false' => ! config('app.debug'),
            'Strong APP_KEY' => $this->isStrongApplicationKey(config('app.key')),
            'Valid APP_PREVIOUS_KEYS' => collect(config('app.previous_keys', []))
                ->every(fn (mixed $key): bool => $this->isStrongApplicationKey($key)),
            'HTTPS production application URL' => $this->isProductionHttpsUrl($appUrl),
            'CORS restricted to the application origin' => $this->corsIsRestrictedTo($appUrl),
            'Protected environment file permissions' => $this->environmentFileIsProtected(),
            'MySQL default connection' => config('database.default') === 'mysql'
                && ($mysql['driver'] ?? null) === 'mysql',
            'Dedicated database name' => $this->isDedicatedDatabaseName($mysql['database'] ?? null),
            'Dedicated database user configured' => $this->isDedicatedDatabaseUser($mysql['username'] ?? null),
            'Strong database password configured' => $this->isStrongSecret(
                $mysql['password'] ?? null,
                [$mysql['username'] ?? null, $mysql['database'] ?? null],
                20,
            ),
            'DB_URL disabled to avoid credential override' => blank($mysql['url'] ?? null),
            'MySQL strict mode' => ($mysql['strict'] ?? false) === true,
            'Local MySQL or TLS CA configured' => $this->databaseTransportIsProtected($mysql),
            'Database session storage' => config('session.driver') === 'database',
            'Encrypted session payloads' => (bool) config('session.encrypt'),
            'Secure session cookie' => (bool) config('session.secure'),
            'HttpOnly session cookie' => (bool) config('session.http_only'),
            'Safe SameSite session cookie' => in_array(config('session.same_site'), ['lax', 'strict'], true),
            'Host-only session cookie' => blank(config('session.domain')),
            'Bcrypt work factor at least 12' => config('hashing.driver') === 'bcrypt'
                && (int) config('hashing.bcrypt.rounds') >= 12,
            'Database queues' => config('queue.default') === 'database',
            'Job reservation exceeds worker timeout' => config('queue.connections.database.retry_after') > max(
                120,
                (int) config('notifications.timeout'),
                (int) config('reports.exports.timeout'),
            ),
            'Frontend production build exists' => is_file(base_path('frontend/quasar/dist/spa/index.html')),
            'Storage writable' => is_writable(storage_path()) && is_writable(base_path('bootstrap/cache')),
            'Production SMTP configured' => $this->productionMailIsConfigured(),
            'Strong Meta App Secret' => $this->isStrongSecret(config('services.whatsapp.app_secret'), [], 32),
        ];
    }

    /**
     * @return array<string, bool>
     */
    public function databaseChecks(): array
    {
        $checks = [
            'Database reachable' => false,
            'Connected database account matches configuration' => false,
            'Database grants limited to application CRUD' => false,
            'No seeded default passwords' => false,
            'All stored secrets encrypted and readable' => false,
            'Strong WhatsApp webhook verify token' => false,
        ];

        DB::select('SELECT 1');
        $checks['Database reachable'] = true;

        $connection = DB::connection();
        $database = (string) $connection->getConfig('database');
        $username = (string) $connection->getConfig('username');

        if ($connection->getDriverName() === 'mysql') {
            try {
                $account = (string) (DB::selectOne('SELECT CURRENT_USER() AS account')->account ?? '');
                $checks['Connected database account matches configuration'] = hash_equals(
                    strtolower($username),
                    strtolower(strstr($account, '@', true) ?: $account),
                );

                $grantRows = DB::select('SHOW GRANTS FOR CURRENT_USER');
                $grants = collect($grantRows)
                    ->flatMap(fn (object $row): array => array_values((array) $row))
                    ->map(fn (mixed $grant): string => (string) $grant)
                    ->all();
                $checks['Database grants limited to application CRUD'] = $this->databaseGrantsAreScoped(
                    $grants,
                    $database,
                );
            } catch (\Throwable) {
                // The individual account and grant checks remain false.
            }
        }

        $checks['No seeded default passwords'] = ! User::query()
            ->whereIn('email', ['admin@siges.local', 'tecnico@siges.local'])
            ->get()
            ->contains(fn (User $user): bool => Hash::check('password', $user->password));

        $checks['All stored secrets encrypted and readable'] = SystemSetting::query()
            ->where('is_secret', true)
            ->get()
            ->every(function (SystemSetting $setting): bool {
                if ($setting->hasLegacySecret()) {
                    return false;
                }

                if (! $setting->hasEncryptedSecret()) {
                    return true;
                }

                try {
                    $setting->resolvedValue();

                    return true;
                } catch (\Throwable) {
                    return false;
                }
            });

        try {
            $checks['Strong WhatsApp webhook verify token'] = WhatsappVerifyToken::isSecure(
                SettingValue::get('whatsapp_business_verify_token'),
            );
        } catch (\Throwable) {
            // Corrupted or unreadable ciphertext must fail closed.
        }

        return $checks;
    }

    /**
     * @param  list<string>  $grants
     */
    public function databaseGrantsAreScoped(array $grants, string $database): bool
    {
        if ($grants === [] || ! $this->isDedicatedDatabaseName($database)) {
            return false;
        }

        $allowedPrivileges = ['SELECT', 'INSERT', 'UPDATE', 'DELETE'];
        $hasApplicationGrant = false;

        foreach ($grants as $grant) {
            if (preg_match('/^GRANT USAGE ON \*\.\*/i', $grant) === 1) {
                if (str_contains(strtoupper($grant), 'WITH GRANT OPTION')) {
                    return false;
                }

                continue;
            }

            if (preg_match('/^GRANT (.+) ON `?([^`.\s]+)`?\.\* TO /i', $grant, $matches) !== 1
                || ! hash_equals(strtolower($database), strtolower($matches[2]))
                || str_contains(strtoupper($grant), 'WITH GRANT OPTION')) {
                return false;
            }

            $privileges = array_map(
                static fn (string $privilege): string => strtoupper(trim($privilege)),
                explode(',', $matches[1]),
            );

            if ($privileges === [] || array_diff($privileges, $allowedPrivileges) !== []) {
                return false;
            }

            $hasApplicationGrant = true;
        }

        return $hasApplicationGrant;
    }

    private function isStrongApplicationKey(mixed $key): bool
    {
        if (! is_string($key) || $key === '') {
            return false;
        }

        $decoded = str_starts_with($key, 'base64:')
            ? base64_decode(substr($key, 7), true)
            : $key;

        return is_string($decoded)
            && Encrypter::supported($decoded, (string) config('app.cipher'))
            && count(array_unique(str_split($decoded))) >= 12;
    }

    private function isProductionHttpsUrl(mixed $url): bool
    {
        if (! is_string($url) || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }

        $parts = parse_url($url);
        $host = strtolower((string) ($parts['host'] ?? ''));

        if (($parts['scheme'] ?? null) !== 'https'
            || $host === ''
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['query'])
            || isset($parts['fragment'])
            || in_array($host, ['localhost', '127.0.0.1', '::1', 'example.com', 'example.org', 'example.net'], true)
            || str_ends_with($host, '.local')
            || str_ends_with($host, '.test')
            || str_ends_with($host, '.invalid')
            || str_ends_with($host, '.example.com')
            || str_ends_with($host, '.example.org')
            || str_ends_with($host, '.example.net')) {
            return false;
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
        }

        return str_contains($host, '.');
    }

    private function corsIsRestrictedTo(string $appUrl): bool
    {
        $origins = array_values(array_filter(config('cors.allowed_origins', []), 'is_string'));
        $patterns = config('cors.allowed_origins_patterns', []);

        if (count($origins) !== 1 || $patterns !== []) {
            return false;
        }

        return $this->normalizedOrigin($origins[0]) === $this->normalizedOrigin($appUrl)
            && $this->isProductionHttpsUrl($origins[0]);
    }

    private function normalizedOrigin(string $url): ?string
    {
        $parts = parse_url($url);

        if (! isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        return strtolower($parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : ''));
    }

    private function environmentFileIsProtected(): bool
    {
        $path = base_path('.env');
        $permissions = is_file($path) ? fileperms($path) : false;

        return is_int($permissions) && (($permissions & 0027) === 0);
    }

    private function isDedicatedDatabaseName(mixed $database): bool
    {
        return is_string($database)
            && preg_match('/^[a-zA-Z0-9_]{2,64}$/', $database) === 1
            && ! in_array(strtolower($database), [
                'information_schema', 'laravel', 'mysql', 'performance_schema', 'sys', 'test',
            ], true);
    }

    private function isDedicatedDatabaseUser(mixed $username): bool
    {
        return is_string($username)
            && preg_match('/^[a-zA-Z0-9_]{4,32}$/', $username) === 1
            && ! in_array(strtolower($username), [
                'admin', 'dev', 'forge', 'homestead', 'laravel', 'mysql', 'root', 'siges', 'test',
            ], true);
    }

    /**
     * @param  list<mixed>  $disallowedValues
     */
    private function isStrongSecret(mixed $secret, array $disallowedValues, int $minimumLength): bool
    {
        if (! is_string($secret)
            || strlen($secret) < $minimumLength
            || $secret !== trim($secret)
            || count(array_unique(str_split($secret))) < 8
            || preg_match('/^(.{1,16})\1+$/', $secret) === 1) {
            return false;
        }

        $normalized = strtolower($secret);
        $unsafe = ['change-me', 'changeme', 'default', 'password', 'secret', 'siges', 'token'];

        return ! in_array($normalized, $unsafe, true)
            && collect($disallowedValues)
                ->filter(fn (mixed $value): bool => is_string($value) && $value !== '')
                ->every(fn (string $value): bool => ! hash_equals(strtolower($value), $normalized));
    }

    /**
     * @param  array<string, mixed>  $mysql
     */
    private function databaseTransportIsProtected(array $mysql): bool
    {
        $host = strtolower((string) ($mysql['host'] ?? ''));

        return in_array($host, ['127.0.0.1', 'localhost', '::1'], true)
            || ($mysql['options'] ?? []) !== [];
    }

    private function productionMailIsConfigured(): bool
    {
        if (config('mail.default') !== 'smtp') {
            return false;
        }

        $smtp = config('mail.mailers.smtp', []);
        $host = (string) ($smtp['host'] ?? '');
        $from = (string) config('mail.from.address');
        $fromDomain = str_contains($from, '@') ? substr(strrchr($from, '@'), 1) : '';
        $port = (int) ($smtp['port'] ?? 0);

        return blank($smtp['url'] ?? null)
            && in_array($smtp['scheme'] ?? null, ['tls', 'smtps'], true)
            && $port >= 1
            && $port <= 65535
            && $this->isProductionHttpsUrl('https://'.$host)
            && filter_var($from, FILTER_VALIDATE_EMAIL) !== false
            && $this->isProductionHttpsUrl('https://'.$fromDomain);
    }
}
