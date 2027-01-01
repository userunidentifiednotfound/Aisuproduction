<?php
// =============================================================
//  routes/contact.php — Contact Form (PHP port)
//  Frontend: contact.html
//  Admin panel: (none — contact messages go to email)
//  API prefix: /api/contact
// =============================================================

$path   = $GLOBALS['SUB_PATH'];
$method = $GLOBALS['METHOD'];

// ── SEND (Public) ────────────────────────────────────────────
if ($path === '/send' && $method === 'POST') {
    $data = get_request_data();
    $missing = validate_required($data, ['name','email','subject','message']);
    if ($missing) err('Missing: ' . implode(', ', $missing));

    $doc = DB::insert('contacts', [
        'name'    => $data['name'],
        'email'   => strtolower(trim($data['email'])),
        'mobile'  => $data['mobile'] ?? '',
        'subject' => $data['subject'],
        'message' => $data['message'],
        'state'   => $data['state'] ?? '',
        'status'  => 'unread',
    ]);
    try { notify_roles_inapp(['super_admin'], 'contact_message', 'New Contact Message', ($doc['name'] ?? 'Visitor') . ': ' . ($doc['subject'] ?? 'Contact form message'), 'admin?panel=contact-messages'); } catch (Throwable $e) {}
    ok(['ref' => $doc['_id']], 'Message received! We will get back to you within 48 hours.', 201);
}

// ── LIST (Admin) ─────────────────────────────────────────────
if ($path === '/' && $method === 'GET') {
    $claims = JWTHandler::verifyRequest();
    if (!$claims || !in_array($claims['role'] ?? '', ['super_admin'])) {
        err('Authentication required', 401);
    }
    ok(DB::findAll('contacts'));
}

// ── MARK READ ────────────────────────────────────────────────
if (preg_match('#^/([^/]+)/read$#', $path, $matches) && $method === 'POST') {
    require_role('super_admin');
    DB::updateOne('contacts', $matches[1], ['status' => 'read']);
    ok(null, 'Marked as read');
}

// ── DELETE (Super Admin) ──────────────────────────────────────────────────────────
if (preg_match('#^/([^/]+)$#', $path, $matches) && $method === 'DELETE') {
    require_role('super_admin');
    $existing = DB::findOne('contacts', '_id', $matches[1]);
    if (!$existing) err('Message not found', 404);
    DB::deleteOne('contacts', $matches[1]);
    ok(null, 'Message deleted');
}

err('Endpoint not found', 404);
