<?php

declare(strict_types=1);

// 試験用：決まった時刻まで待ち、同じ番号のお問い合わせを1件入れる。入れば 1、もう在れば 0 を出す
namespace Chiero\ContactForm;

require __DIR__ . '/../../src/bootstrap.php';

$store = InquiryStore::connect(require __DIR__ . '/../../config.php');
time_sleep_until((float) $argv[2]);
echo $store->add($argv[1], ['name' => '見本', 'company' => '', 'email' => 'a@example.com', 'tel' => '', 'topic' => 'その他', 'message' => 'x'], str_repeat('0', 64)) ? '1' : '0';
