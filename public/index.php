<?php

declare(strict_types=1);

// 失敗の中身は記録にだけ残し、画面には出さない
ini_set('display_errors', '0');

require __DIR__ . '/../src/bootstrap.php';

(new Chiero\ContactForm\App(require __DIR__ . '/../config.php'))->run();
