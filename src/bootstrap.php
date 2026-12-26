<?php

declare(strict_types=1);

// 実行に必要な外部の部品はありません。クラスはこの数行で読み込みます。
spl_autoload_register(static function (string $class): void {
    $prefix = 'Chiero\\ContactForm\\';
    if (str_starts_with($class, $prefix)) {
        $file = __DIR__ . '/' . substr($class, strlen($prefix)) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});

date_default_timezone_set('Asia/Tokyo');
mb_internal_encoding('UTF-8');
