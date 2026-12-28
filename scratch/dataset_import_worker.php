<?php

use App\Http\Controllers\DtsenController;
use App\Services\DatasetImportJob;
use Illuminate\Http\Request;

require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$id = $argv[1] ?? '';
$job = DatasetImportJob::claim($id);
if (!$job) exit(1);
try {
    if (DatasetImportJob::cancelled($id)) {
        DatasetImportJob::finish($id, ['status' => 'cancelled']);
        exit(0);
    }
    $request = Request::create('/dtsen/import-local', 'POST',
        ['selected_file' => $job['file']], [], [], ['HTTP_ACCEPT' => 'application/json']);
    $response = $app->make(DtsenController::class)->importLocalPath($request, $id);
    $result = json_decode($response->getContent(), true) ?: [];
    $status = !empty($result['cancelled']) ? 'cancelled'
        : (!empty($result['success']) ? 'completed' : 'failed');
    DatasetImportJob::finish($id, array_merge($job, $result, ['status' => $status]));
    exit($status === 'failed' ? 1 : 0);
} catch (\Throwable $e) {
    DatasetImportJob::finish($id, array_merge($job, ['status' => 'failed', 'message' => $e->getMessage()]));
    exit(1);
}
