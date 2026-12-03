<?php

declare(strict_types=1);
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\It\ItDashboardController;
use App\Http\Controllers\Api\It\ItTicketEvaluationController;
use App\Http\Controllers\Api\Transport\VehicleMaintenanceController;
use App\Models\ItTicket;
use App\Models\User;
use App\Services\It\ItMetricsService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

$root = dirname(__DIR__);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (config('database.default') !== 'mysql') {
    throw new RuntimeException('MySQL is not the default');
}
$db = DB::connection();
if ($db->getDatabaseName() !== 'siges') {
    throw new RuntimeException('Unexpected database');
}
$user = User::role('Administrador Geral')->firstOrFail();
$request = Request::create('/', 'GET');
$request->setUserResolver(fn () => $user);
$checks = [
    'dashboard' => app(DashboardController::class)->__invoke($request),
    'it_dashboard' => app(ItDashboardController::class)->operational($request, app(ItMetricsService::class)),
    'recurrences' => app(ItDashboardController::class)->recurrences($request),
    'evaluations' => app(ItTicketEvaluationController::class)->stats($request),
    'maintenance' => app(VehicleMaintenanceController::class)->summary($request),
];
foreach ($checks as $name => $response) {
    if ($response->getStatusCode() !== 200) {
        throw new RuntimeException('Failed: '.$name);
    }
    echo $name.": OK\n";
}
foreach ($db->select("SELECT TABLE_NAME,AUTO_INCREMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA='siges' AND AUTO_INCREMENT IS NOT NULL") as $table) {
    if ($table->AUTO_INCREMENT <= (int) $db->table($table->TABLE_NAME)->max('id')) {
        throw new RuntimeException('Invalid auto increment: '.$table->TABLE_NAME);
    }
}
echo 'MySQL active; users='.User::count().'; tickets='.ItTicket::withTrashed()->count()."; auto increments OK.\n";
