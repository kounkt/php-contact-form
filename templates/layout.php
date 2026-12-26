<?php

declare(strict_types=1);

/** @var string $__template */
/** @var string $siteName */

// 画面に出す文字は、必ずこれを通す
$h = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$step = ['form' => 1, 'confirm' => 2, 'done' => 3][$__template];
$title = ['form' => 'お問い合わせ', 'confirm' => '内容の確認', 'done' => '受付完了'][$__template];
$hasError = $__template === 'form' && $errors !== [];
?>
<!DOCTYPE html>
<html lang="ja">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= $hasError ? '入力をご確認ください｜' : '' ?><?= $h($title) ?>｜<?= $h($siteName) ?></title>
<link rel="stylesheet" href="style.css">
</head>
<body>
<header><p class="site"><?= $h($siteName) ?></p></header>
<main>
<h1><?= $h($title) ?></h1>
<ol class="steps">
<?php foreach (['入力', '確認', '完了'] as $i => $label): ?>
<li<?= $i + 1 === $step ? ' aria-current="step"' : '' ?>><?= $h($label) ?></li>
<?php endforeach ?>
</ol>
<?php require __DIR__ . '/' . $__template . '.php' ?>
</main>
</body>
</html>
