<?php
// =============================================================
//  routes/activity.php – Recent Activity Feed (Jurisdiction-scoped)
//  API prefix: /api/activity
// =============================================================

require_once __DIR__ . '/../rbac.php';

$path   = $GLOBALS['SUB_PATH'];
$method = $GLOBALS['METHOD'];

// ── GET / ─────────────────────────────────────────────────────
if ($path === '/' && $method === 'GET') {
    $claims = require_auth();
    $limit  = max(1, min(50, intval($_GET['limit'] ?? 12)));
    $isSA   = is_super_admin($claims);
    $myId   = (string)($claims['sub'] ?? '');
    $myName = strtolower(trim((string)($claims['name'] ?? '')));
    $myState = strtolower(trim((string)($claims['state'] ?? '')));

    $logs = [];
    try {
        $logs = DB::query(
            "SELECT action,
                    resource    AS collection,
                    resource_id AS record_id,
                    user_id     AS actor_id,
                    user_name   AS actor_name,
                    user_role   AS actor_role,
                    details     AS notes,
                    created_at
             FROM audit_log
             ORDER BY created_at DESC
             LIMIT " . ($isSA ? ($limit * 2) : ($limit * 8))
        );
    } catch (Throwable $e) {
        ok(['activities' => [], 'total' => 0]);
    }

    $activities = [];
    foreach ($logs as $log) {
        $action     = (string)($log['action'] ?? '');
        $collection = (string)($log['collection'] ?? '');
        $recordId   = (string)($log['record_id'] ?? '');
        $actorId    = (string)($log['actor_id'] ?? '');
        $actor      = trim((string)($log['actor_name'] ?? 'System')) ?: 'System';
        $actorRole  = (string)($log['actor_role'] ?? '');
        $notes      = (string)($log['notes'] ?? '');
        $ts         = (string)($log['created_at'] ?? '');

        // Org members see STRICTLY their own organizational activities
        if (!$isSA) {
            $isOwn = ($actorId !== '' && $actorId === $myId) || ($actorId === '' && $myName !== '' && strtolower($actor) === $myName);
            if (!$isOwn) continue;
        }

        $msg = match(true) {
            str_contains($action, 'approve_member')      => "$actor approved a primary member application",
            str_contains($action, 'reject_member')       => "$actor rejected a primary member application",
            str_contains($action, 'assign_designation')  => "$actor assigned a designation (pending approval)",
            str_contains($action, 'approve_desig')       => "$actor approved a designation",
            str_contains($action, 'reject_desig')        => "$actor rejected a designation",
            str_contains($action, 'promotion_request')   => "$actor submitted a promotion / team change request",
            str_contains($action, 'approve_promo')       => "$actor approved a promotion / team change",
            str_contains($action, 'reject_promo')        => "$actor rejected a promotion / team change",
            str_contains($action, 'descriptive_update')  => "$actor added a descriptive member update",
            str_contains($action, 'create_event')        => "$actor created an event",
            str_contains($action, 'approve_event')       => "$actor approved an event",
            str_contains($action, 'create_competition')  => "$actor created a competition",
            str_contains($action, 'request_evaluator')   => "$actor requested an evaluator assignment (pending approval)",
            str_contains($action, 'assign_evaluator')    => "$actor assigned an evaluator",
            str_contains($action, 'approve_content')     => "$actor approved & published content",
            str_contains($action, 'reject_content')      => "$actor rejected content",
            str_contains($action, 'bulk_issue_cert')     => "$actor submitted bulk certificate requests",
            str_contains($action, 'issue_cert')          => "$actor issued / submitted a certificate",
            str_contains($action, 'revoke_cert')         => "$actor revoked a certificate",
            str_contains($action, 'approve_affil')       => "$actor approved an affiliation",
            str_contains($action, 'update_complaint')    => "$actor updated a complaint status",
            str_contains($action, 'renewal_')            => "$actor processed a membership renewal",
            str_contains($action, 'delete_member')       => "$actor deleted a member record",
            str_contains($action, 'delegation')          => "$actor updated event editors/viewers",
            str_contains($action, 'login')               => "$actor signed in",
            default                                      => ucfirst(str_replace(['_', '.'], ' ', $action)) . ($actor ? " by $actor" : ''),
        };

        $type = match(true) {
            str_contains($collection, 'member') || str_contains($collection, 'desig') || str_contains($collection, 'promo') => 'member',
            str_contains($collection, 'cert')      => 'certificate',
            str_contains($collection, 'complaint') => 'complaint',
            str_contains($collection, 'event') || str_contains($collection, 'comp') || str_contains($collection, 'eval') => 'event',
            str_contains($collection, 'proctor')   => 'security',
            default                                => 'general',
        };

        $status = match(true) {
            str_contains($action, 'approve')  => 'approved',
            str_contains($action, 'reject')   => 'rejected',
            str_contains($action, 'request') || str_contains($action, 'assign_designation') || str_contains($action, 'pending') => 'pending',
            default                           => 'recorded',
        };

        $activities[] = [
            'message'     => $msg,
            'description' => $msg . ($notes !== '' && strlen($notes) <= 100 ? " ($notes)" : ''),
            'type'        => $type,
            'status'      => $status,
            'record_id'   => $recordId,
            'actor'       => $actor,
            'action'      => $action,
            'collection'  => $collection,
            'created_at'  => $ts,
        ];

        if (count($activities) >= $limit) break;
    }

    ok(['activities' => $activities, 'total' => count($activities)]);
}

err('Endpoint not found', 404);
