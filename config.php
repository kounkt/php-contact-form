<?php

declare(strict_types=1);

// 設定は、環境変数か、同じ場所に置く config.local.php で渡します（両方に在れば config.local.php が勝ちます）。
// 何も渡さなければ、手元で試せる形（SQLite・メールは送らずファイルに書き出し）で動きます。
$env = static fn (string $name, string $default): string => getenv($name) === false ? $default : (string) getenv($name);

$config = [
    'site_name' => $env('SITE_NAME', '見本の工務店'),
    'db_dsn' => $env('DB_DSN', 'sqlite:' . __DIR__ . '/var/inquiries.sqlite'),
    'db_user' => $env('DB_USER', ''),
    'db_password' => $env('DB_PASSWORD', ''),
    // file＝送らずに var/mail へ書き出す（試用）／mail＝サーバーの mail() で送る
    'mail_mode' => $env('MAIL_MODE', 'file'),
    'mail_dir' => $env('MAIL_DIR', __DIR__ . '/var/mail'),
    'mail_from' => $env('MAIL_FROM', 'noreply@example.com'),
    'mail_to' => $env('MAIL_TO', 'owner@example.com'),
    // 個人情報の取り扱いのページ。入れると、同意の欄からリンクする
    'privacy_url' => $env('PRIVACY_URL', ''),
    // 同じ接続元から、この秒数の間に受け付ける件数
    'limit_count' => (int) $env('LIMIT_COUNT', '5'),
    'limit_seconds' => (int) $env('LIMIT_SECONDS', '600'),
    'key_file' => $env('KEY_FILE', __DIR__ . '/var/key'),
];

$local = $env('CONFIG_FILE', __DIR__ . '/config.local.php');

return is_file($local) ? array_replace($config, require $local) : $config;
