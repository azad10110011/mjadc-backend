<?php
// Session 66: per-user phone contacts, uploaded from a user's device via Remote Device Control (GET_CONTACTS).
// Used so the Staff Messages colleague list can show the NAME the viewing user saved a colleague's number under
// (falling back to the official name). Numbers are matched by their last 10 digits, so +880 / 0 / spaces / dashes
// all match (Bangladesh mobile numbers).

if (!function_exists('contactsEnsureSchema')) {
function contactsEnsureSchema(): void
{
    static $done = false;
    if ($done) return;
    Database::query(
        "CREATE TABLE IF NOT EXISTS user_contacts (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL,
            phone_norm VARCHAR(20) NOT NULL,
            display_name VARCHAR(190) NOT NULL,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_user_phone (user_id, phone_norm),
            KEY k_user (user_id)
        )"
    );
    Database::query(
        "CREATE TABLE IF NOT EXISTS user_contacts_meta (
            user_id INT PRIMARY KEY,
            count INT NOT NULL DEFAULT 0,
            uploaded_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            uploaded_by INT NULL
        )"
    );
    $done = true;
}}

/** Last 10 digits of a phone number — the match key. '' when there is nothing usable. */
if (!function_exists('contactsNormalize')) {
function contactsNormalize(?string $raw): string
{
    $digits = preg_replace('/\D+/', '', (string)$raw);
    if ($digits === '') return '';
    // drop a Bangladesh country code so "+8801..." and "01..." match
    if (strlen($digits) > 11 && strpos($digits, '880') === 0) $digits = substr($digits, 3);
    return strlen($digits) > 10 ? substr($digits, -10) : $digits;
}}

/** Replace one user's uploaded contacts. $contacts = [['name'=>.., 'numbers'=>[..]], ...]. Returns rows stored. */
if (!function_exists('contactsStoreForUser')) {
function contactsStoreForUser(int $userId, array $contacts, ?int $uploadedBy = null): int
{
    if ($userId <= 0) return 0;
    contactsEnsureSchema();
    // one name per normalized number (first non-empty name wins)
    $map = [];
    foreach ($contacts as $c) {
        if (!is_array($c)) continue;
        $name = trim((string)($c['name'] ?? ''));
        $numbers = $c['numbers'] ?? ($c['number'] ?? null);
        if (!is_array($numbers)) $numbers = $numbers === null ? [] : [$numbers];
        foreach ($numbers as $num) {
            $norm = contactsNormalize((string)$num);
            if ($norm === '' || $name === '') continue;
            if (!isset($map[$norm])) $map[$norm] = mb_substr($name, 0, 190);
        }
    }
    $pdo = Database::getInstance();
    $pdo->beginTransaction();
    try {
        Database::query("DELETE FROM user_contacts WHERE user_id = ?", [$userId]);
        foreach ($map as $norm => $name) {
            Database::query(
                "INSERT INTO user_contacts (user_id, phone_norm, display_name) VALUES (?, ?, ?)
                 ON DUPLICATE KEY UPDATE display_name = VALUES(display_name)",
                [$userId, $norm, $name]
            );
        }
        Database::query(
            "INSERT INTO user_contacts_meta (user_id, count, uploaded_by) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE count = VALUES(count), uploaded_by = VALUES(uploaded_by), uploaded_at = NOW()",
            [$userId, count($map), $uploadedBy]
        );
        $pdo->commit();
    } catch (\Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    return count($map);
}}

/** [normalized phone => saved name] for the numbers this user saved. $onlyNumbers limits the lookup. */
if (!function_exists('contactsNamesFor')) {
function contactsNamesFor(int $userId, array $onlyNumbers = []): array
{
    if ($userId <= 0) return [];
    contactsEnsureSchema();
    $norms = [];
    foreach ($onlyNumbers as $n) { $x = contactsNormalize((string)$n); if ($x !== '') $norms[$x] = true; }
    if (!$norms) {
        $rows = Database::fetchAll("SELECT phone_norm, display_name FROM user_contacts WHERE user_id = ?", [$userId]);
    } else {
        $keys = array_keys($norms);
        $in = implode(',', array_fill(0, count($keys), '?'));
        $rows = Database::fetchAll("SELECT phone_norm, display_name FROM user_contacts WHERE user_id = ? AND phone_norm IN ($in)", array_merge([$userId], $keys));
    }
    $out = [];
    foreach ($rows as $r) $out[(string)$r['phone_norm']] = (string)$r['display_name'];
    return $out;
}}

/** How many contacts this user has uploaded, and when. */
if (!function_exists('contactsMeta')) {
function contactsMeta(int $userId): array
{
    contactsEnsureSchema();
    $r = Database::fetch("SELECT count, uploaded_at FROM user_contacts_meta WHERE user_id = ?", [$userId]);
    return ['count' => (int)($r['count'] ?? 0), 'uploaded_at' => $r['uploaded_at'] ?? null];
}}
