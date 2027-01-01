<?php
// =============================================================
//  points_lib.php — encouragement points ledger
//  One place that writes points, so every caller is idempotent
//  per (user, reason, ref) and a replay cannot inflate a total.
// =============================================================

function award_points(string $userId, string $reason, int $points, string $ref = ''): void
{
    if ($userId === '' || $points === 0) return;
    $existing = DB::findMany('points_ledger', null, null, [
        'user_id' => $userId, 'reason' => $reason, 'ref' => $ref,
    ]);
    if ($existing) return;
    DB::insert('points_ledger', [
        'user_id'    => $userId,
        'reason'     => $reason,
        'points'     => $points,
        'ref'        => $ref,
        'created_at' => gmdate('Y-m-d\TH:i:s\Z'),
    ]);
}
