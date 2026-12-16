<?php

/**
 * 測試專用：產生 Ed25519 金鑰對，寫入檔案（不輸出任何內容）。
 *
 * 用法：php generate_key.php <secret-key-path> <public-spki-base64-path>
 */
if ($argc !== 3) {
    fwrite(STDERR, "usage: generate_key.php <secret> <public-b64>\n");
    exit(1);
}

$pair = sodium_crypto_sign_keypair();
$secret = sodium_crypto_sign_secretkey($pair);
$public = sodium_crypto_sign_publickey($pair);

file_put_contents($argv[1], $secret);
chmod($argv[1], 0600);

$der = hex2bin('302a300506032b6570032100') . $public;
file_put_contents($argv[2], base64_encode($der));
chmod($argv[2], 0644);
