<?php
/**
 * ZapCRM - BroadcastService.php + ScheduleService.php
 * Processa transmissões agendadas e mensagens programadas.
 */

class BroadcastService {
    private const MAX_DAILY  = 500;  // Máximo por terminal por dia
    private const MIN_DELAY  = 3;    // Segundos mínimos entre envios
    private const BATCH      = 30;   // Lote por execução do cron

    public static function processPending(): void {
        $now = date('Y-m-d H:i:s');
        $lists = DB::rows(
            "SELECT bl.*, t.zapi_instance, t.zapi_token, t.zapi_client_token,
                    t.daily_msg_count, t.daily_msg_date, t.id as terminal_id
             FROM broadcast_lists bl
             JOIN terminals t ON t.id=bl.terminal_id
             WHERE bl.status IN ('sending','scheduled')
               AND (bl.scheduled_at IS NULL OR bl.scheduled_at<=?)
               AND t.active=1",
            [$now]
        );
        foreach ($lists as $list) self::process($list);
    }

    private static function process(array $list): void {
        $today = date('Y-m-d');
        $daily = ($list['daily_msg_date']===$today) ? (int)$list['daily_msg_count'] : 0;

        if ($daily >= self::MAX_DAILY) {
            error_log("[Broadcast #{$list['id']}] Limite diário atingido.");
            return;
        }

        DB::run("UPDATE broadcast_lists SET status='sending',started_at=COALESCE(started_at,NOW()) WHERE id=?",[$list['id']]);

        $contacts = DB::rows(
            "SELECT * FROM broadcast_contacts WHERE broadcast_id=? AND status='pending' LIMIT ".self::BATCH,
            [$list['id']]
        );

        if (!$contacts) {
            DB::run("UPDATE broadcast_lists SET status='sent',finished_at=NOW() WHERE id=?",[$list['id']]);
            return;
        }

        $interval = max((int)($list['interval_sec']??3), self::MIN_DELAY);
        $zapi = new ZapiService($list);

        foreach ($contacts as $c) {
            if ($daily >= self::MAX_DAILY) break;
            try {
                $r = $zapi->sendByType(
                    $c['phone'], $list['message_type'], $list['message_content'],
                    $list['media_url']??'', $list['media_caption']??'', $list['filename']??''
                );
                $ok = isset($r['_code']) && $r['_code'] < 300;
                DB::run("UPDATE broadcast_contacts SET status=?,sent_at=?,error_msg=?,zapi_message_id=? WHERE id=?",
                    [$ok?'sent':'error', $ok?date('Y-m-d H:i:s'):null, $ok?null:json_encode($r), $r['messageId']??null, $c['id']]);
                if ($ok) {
                    $daily++;
                    DB::run("UPDATE broadcast_lists SET sent_count=sent_count+1 WHERE id=?",[$list['id']]);
                    DB::run("UPDATE terminals SET daily_msg_count=?,daily_msg_date=? WHERE id=?",[$daily,$today,$list['terminal_id']]);
                } else {
                    DB::run("UPDATE broadcast_lists SET error_count=error_count+1 WHERE id=?",[$list['id']]);
                }
            } catch(Throwable $e) {
                DB::run("UPDATE broadcast_contacts SET status='error',error_msg=? WHERE id=?",[$e->getMessage(),$c['id']]);
            }
            sleep($interval);
        }
    }
}

class ScheduleService {
    public static function processDue(): void {
        $due = DB::rows(
            "SELECT s.*, t.zapi_instance, t.zapi_token, t.zapi_client_token,
                    c.phone as contact_phone
             FROM schedules s
             JOIN contacts c ON c.id=s.contact_id
             JOIN terminals t ON t.id=s.terminal_id
             WHERE s.status='pending' AND s.scheduled_at<=NOW()",
            []
        );
        foreach ($due as $s) {
            try {
                $zapi = new ZapiService($s);
                $zapi->sendByType($s['contact_phone'], $s['message_type'], $s['message_content'], $s['media_url']??'');
                DB::run("UPDATE schedules SET status='sent',sent_at=NOW() WHERE id=?",[$s['id']]);
            } catch(Throwable $e) {
                DB::run("UPDATE schedules SET status='error',error_msg=? WHERE id=?",[$e->getMessage(),$s['id']]);
            }
        }
    }
}
