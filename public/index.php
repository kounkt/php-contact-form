<?php

declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

(new Chiero\ContactForm\App(require __DIR__ . '/../config.php'))->run();
