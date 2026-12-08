<?php

declare(strict_types=1);

use CCS\Messaging\Broker;
use CCS\Notifications\Delivery;
use CCS\Runtime;
use CCS\Workers\Dispatcher;

require dirname(__DIR__) . '/bootstrap.php';
ini_set('display_errors', '0');
$role = $argv[1] ?? '';
if (!in_array($role, ['dispatch','consume','notify','maintain'], true)) {
    exit(2);
}
$stop = false;
$refresh = 0;
$service = null;
$broker = null;
$heartbeatAt = 0;
if (function_exists('pcntl_async_signals')) {
    pcntl_async_signals(true);
    $shutdown = static function () use (&$stop): void { $stop = true; };
    pcntl_signal(SIGTERM, $shutdown);
    pcntl_signal(SIGINT, $shutdown);
    // The PHP-FPM base image uses SIGQUIT as the Docker stop signal.
    pcntl_signal(SIGQUIT, $shutdown);
}
while (!$stop) {
    try {
        if ($role === 'maintain') {
            $service = Runtime::service();
            [$crypto,,,$kid] = Runtime::keys()->load();
            $changed = \CCS\Workers\Maintenance::rewrap($service->db, $crypto, $kid);
            $service->db->query('INSERT INTO worker_health(id) VALUES (?) ON CONFLICT (id) DO UPDATE SET last_update=now()',[$role]);
            sleep($changed ? 1 : 30);
            continue;
        }
        if ($service === null || time() >= $refresh) {
            $service = Runtime::service();
            if ($role !== 'notify') {
                $broker = new Broker();
                if ($role === 'consume') {$broker->subscribe();}
            }
            if (time() >= $heartbeatAt) {
                $service->db->query('INSERT INTO worker_health(id) VALUES (?) ON CONFLICT (id) DO UPDATE SET last_update=now()',[$role]);
                $heartbeatAt = time()+10;
            }
            $refresh = time()+10;
        }
        if ($role === 'notify') {
            $worked = Delivery::once($service->db,Runtime::keys()->load(budgetReader: $service->db)[2]);
        } else {
            if ($broker === null) {throw new LogicException('Worker broker unavailable.');}
            if ($role === 'consume') {
                $broker->next($service->ops->process(...));
                continue;
            }
            $worked = Dispatcher::once($service->db,$broker);
        }
        if (!$worked) {usleep(100000);}
    } catch (Throwable $failure) {
        // Closing the consumer socket requeues deliveries which have not been ACKed.
        $broker = null;
        $service = null;
        error_log(json_encode(['worker'=>$role,'event'=>'reconnect','category'=>get_class($failure)],JSON_THROW_ON_ERROR));
        usleep(500000);
    }
}
