<?php
// Unified public verification by OPAQUE CODE (Session 134).
//   GET /api/public/verify?c=<code>
// The code carries NO id — it maps server-side to {kind, ref}. Reuses the per-kind result builders so the
// scanned page is identical to the legacy endpoints, without ever exposing a student/DB id in the URL.
// Requires utils/VerifyCodes.php and the three public verify route files (for the *Result builders).

$router->get('/api/public/verify', function () {
    $code = trim($_GET['c'] ?? '');
    $resolved = function_exists('verifyCodeResolve') ? verifyCodeResolve($code) : null;
    if (!$resolved) {
        Response::success(['verified' => false, 'message' => 'This QR code is not valid.']);
    }
    $kind = $resolved['kind'];
    $ref = $resolved['ref'];

    if ($kind === 'id' && function_exists('idVerifyResult')) {
        $out = idVerifyResult((string)($ref['a'] ?? ''), (int)($ref['id'] ?? 0));
        $out['kind'] = 'id';
        Response::success($out);
    }
    if ($kind === 'transcript' && function_exists('transcriptVerifyResult')) {
        $out = transcriptVerifyResult((string)($ref['s'] ?? ''), (int)($ref['e'] ?? 0));
        $out['kind'] = 'transcript';
        Response::success($out);
    }
    if ($kind === 'admit' && function_exists('examFeeVerifyResult')) {
        $out = examFeeVerifyResult((string)($ref['s'] ?? ''), (int)($ref['y'] ?? 0), (string)($ref['x'] ?? ''));
        $out['kind'] = 'admit';
        Response::success($out);
    }
    Response::success(['verified' => false, 'message' => 'This QR code is not valid.']);
});
