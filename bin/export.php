<?php

declare(strict_types=1);

// 届いたお問い合わせを CSV にする：php bin/export.php > inquiries.csv
namespace Chiero\ContactForm;

require __DIR__ . '/../src/bootstrap.php';

Csv::write(STDOUT, InquiryStore::connect(require __DIR__ . '/../config.php')->all());
