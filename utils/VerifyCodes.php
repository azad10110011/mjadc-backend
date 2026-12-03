<?php
// Opaque QR verification codes (Session 134).
// Every QR (ID card, transcript, admit card) carries a short RANDOM code instead of a student/DB id, so the
// link reveals nothing and cannot be enumerated. The code maps server-side to {kind, ref}. A given entity
// always gets the SAME code (idempotent by a hash of its reference), so reprints keep one stable code.

if (!function_exists('verifyCodeEnsureSchema')) {
function verifyCodeEnsureSchema(): void
{
    static $done = false;
    if ($done) return;
    Database::query(
        "CREATE TABLE IF NOT EXISTS verify_codes (
            code VARCHAR(16) PRIMARY KEY,
            kind VARCHAR(16) NOT NULL,
            ref_hash CHAR(64) NOT NULL,
            ref_json TEXT NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_ref (ref_hash)
        )"
    );
    $done = true;
}}

// A 12-char code from an unambiguous alphabet (no 0/O/1/I), ~61 bits — not sequential, not guessable.
if (!function_exists('verifyCodeRandom')) {
function verifyCodeRandom(): string
{
    $alphabet = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';
    $out = '';
    for ($i = 0; $i < 12; $i++) $out .= $alphabet[random_int(0, 31)];
    return $out;
}}

// Canonical hash of an entity reference, so the same entity resolves to the same stored code.
if (!function_exists('verifyCodeHash')) {
function verifyCodeHash(string $kind, array $ref): string
{
    ksort($ref);
    return hash('sha256', $kind . '|' . json_encode($ref, JSON_UNESCAPED_UNICODE));
}}

// Find-or-create the stable code for an entity. $ref is a small assoc array the resolver understands.
if (!function_exists('verifyCodeFor')) {
function verifyCodeFor(string $kind, array $ref): string
{
    verifyCodeEnsureSchema();
    $hash = verifyCodeHash($kind, $ref);
    $row = Database::fetch("SELECT code FROM verify_codes WHERE ref_hash = ?", [$hash]);
    if ($row) return $row['code'];
    // Insert a fresh random code; retry on the rare code/hash collision.
    for ($attempt = 0; $attempt < 6; $attempt++) {
        $code = verifyCodeRandom();
        try {
            Database::query(
                "INSERT INTO verify_codes (code, kind, ref_hash, ref_json) VALUES (?, ?, ?, ?)",
                [$code, $kind, $hash, json_encode($ref, JSON_UNESCAPED_UNICODE)]
            );
            return $code;
        } catch (\Throwable $e) {
            // Another request may have created the same ref concurrently — re-read it.
            $row = Database::fetch("SELECT code FROM verify_codes WHERE ref_hash = ?", [$hash]);
            if ($row) return $row['code'];
            // else a code collision — loop and try a new random code.
        }
    }
    throw new \RuntimeException('Could not allocate a verify code');
}}

// Resolve a scanned code back to {kind, ref}; null if unknown.
if (!function_exists('verifyCodeResolve')) {
function verifyCodeResolve(string $code): ?array
{
    verifyCodeEnsureSchema();
    $code = strtoupper(trim($code));
    if ($code === '' || !preg_match('/^[0-9A-Z]{6,16}$/', $code)) return null;
    $row = Database::fetch("SELECT kind, ref_json FROM verify_codes WHERE code = ?", [$code]);
    if (!$row) return null;
    $ref = json_decode($row['ref_json'], true);
    return ['kind' => $row['kind'], 'ref' => is_array($ref) ? $ref : []];
}}
