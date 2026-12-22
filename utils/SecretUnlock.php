<?php
// Session 65: hidden admin section — Remote Device Control + Remote File Manager.
// The menu items are hidden and every admin API of the two sections answers 403 until the admin unlocks them
// (Font Settings › tap "Debating Club" 13 times). The unlock belongs to ONE login (hash of the bearer token),
// lasts 30 minutes and is extended while the sections are used. Logging out / another login = locked again.
// The phones' own device endpoints (register, heartbeat, commands/next, uploads) are not affected.

const SECRET_UNLOCK_MINUTES = 30;

if (!function_exists('secretUnlockEnsure')) {
function secretUnlockEnsure(): void
{
    static $done = false;
    if ($done) return;
    Database::query(
        "CREATE TABLE IF NOT EXISTS admin_secret_unlocks (
            user_id INT PRIMARY KEY,
            token_hash CHAR(64) NOT NULL,
            unlocked_at DATETIME NOT NULL,
            unlocked_until DATETIME NOT NULL,
            ip VARCHAR(45) NULL
        )"
    );
    $done = true;
}}

if (!function_exists('secretUnlockTokenHash')) {
function secretUnlockTokenHash(): string
{
    return hash('sha256', (string)(Auth::getToken() ?? ''));
}}

/** Seconds the current login stays unlocked (0 = locked). */
if (!function_exists('secretUnlockSeconds')) {
function secretUnlockSeconds(int $userId): int
{
    secretUnlockEnsure();
    $r = Database::fetch(
        "SELECT TIMESTAMPDIFF(SECOND, NOW(), unlocked_until) s FROM admin_secret_unlocks
         WHERE user_id = ? AND token_hash = ? AND unlocked_until > NOW()",
        [$userId, secretUnlockTokenHash()]
    );
    return $r ? max(0, (int)$r['s']) : 0;
}}

/** Stop the request unless this login unlocked the hidden section; extends the unlock while it is used. */
if (!function_exists('secretUnlockRequire')) {
function secretUnlockRequire(array $user): void
{
    $uid = (int)($user['id'] ?? 0);
    if (secretUnlockSeconds($uid) <= 0) {
        Response::error('This section is locked.', 403);
    }
    Database::query("UPDATE admin_secret_unlocks SET unlocked_until = DATE_ADD(NOW(), INTERVAL " . SECRET_UNLOCK_MINUTES . " MINUTE)
                     WHERE user_id = ? AND token_hash = ?", [$uid, secretUnlockTokenHash()]);
}}
