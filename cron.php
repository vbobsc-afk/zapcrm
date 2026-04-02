<?php
/**
 * ZapCRM - cron.php
 * Configure no hPanel: php /home/USER/domains/DOMAIN/public_html/cron.php
 * Frequência: a cada 1 minuto
 */
if (php_sapi_name()!=='cli') {
    $token=$_GET['token']??'';
    if($token!==env('CRON_TOKEN','zapcrm_cron')) { http_response_code(403); die('Forbidden'); }
}
require_once __DIR__.'/src/Core/bootstrap.php';
require_once __DIR__.'/src/Core/DB.php';
require_once __DIR__.'/src/Core/Http.php';
require_once __DIR__.'/src/Middleware/Middleware.php';
require_once __DIR__.'/src/Services/ZapiService.php';
require_once __DIR__.'/src/Services/BroadcastService.php';

DB::setCompany(0); // sem escopo de empresa no cron
$log=[]; $t=microtime(true);
try { BroadcastService::processPending(); $log[]='Broadcasts:OK'; } catch(Throwable $e){ $log[]='Broadcasts:ERRO:'.$e->getMessage(); error_log('[CRON][Broadcast]'.$e->getMessage()); }
try { ScheduleService::processDue(); $log[]='Schedules:OK'; } catch(Throwable $e){ $log[]='Schedules:ERRO:'.$e->getMessage(); }
try { DB::run("DELETE FROM notifications WHERE created_at<DATE_SUB(NOW(),INTERVAL 30 DAY)",[]); $log[]='Cleanup:OK'; } catch(Throwable){}
$log[]='Time:'.round((microtime(true)-$t)*1000).'ms';
$line=date('Y-m-d H:i:s').' '.implode(' | ',$log);
echo $line."\n";
error_log('[CRON] '.$line);
