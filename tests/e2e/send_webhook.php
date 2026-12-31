<?php
/**
 * Post a signed StegoPay-style webhook to a local callback, the way the engine does (HMAC-SHA256 of "ts.body").
 * Usage: STEGOPAY_TEST_WEBHOOK_SECRET=... php send_webhook.php <callback url> <event type> <payment id> [--bad-sig] [--ts-offset=N]
 * Prints "<http status> <response body>". The secret is read from the environment and never printed.
 */
[$url, $type, $pid] = array_slice($argv, 1, 3) + [null, null, null];
if (!$url || !$type || !$pid) {
    fwrite(STDERR, "usage: php send_webhook.php <url> <type> <payment id> [--bad-sig] [--ts-offset=N]\n");
    exit(2);
}
$secret = (string) getenv('STEGOPAY_TEST_WEBHOOK_SECRET');
$offset = 0;
foreach (array_slice($argv, 4) as $a) {
    if ($a === '--bad-sig') { $secret = 'not-the-secret'; }
    if (strpos($a, '--ts-offset=') === 0) { $offset = (int) substr($a, 12); }
}
$ts = (string) (time() + $offset);
$body = json_encode(['event_id' => 'evt_' . bin2hex(random_bytes(6)), 'type' => $type, 'created_at' => gmdate('c'),
                     'data' => ['payment_id' => $pid, 'status' => substr($type, 8)]], JSON_UNESCAPED_SLASHES);
$ch = curl_init($url);
curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30,
    CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Stego-Timestamp: ' . $ts,
                           'X-Stego-Signature: ' . hash_hmac('sha256', $ts . '.' . $body, $secret)]]);
$out = curl_exec($ch);
echo curl_getinfo($ch, CURLINFO_RESPONSE_CODE), ' ', $out === false ? curl_error($ch) : substr(trim($out), -300), "\n";
