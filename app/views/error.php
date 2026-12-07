<?php
/** @var string $message */
/** @var string $detail */
require __DIR__ . '/header.php';
?>
<section class="card center-card">
  <span class="big-icon" aria-hidden="true"><?= icon('sad') ?></span>
  <h1><?= h($message ?? 'حصلت مشكلة') ?></h1>
  <?php if (!empty($detail)): ?>
    <details class="detail">
      <summary>تفاصيل تقنية</summary>
      <pre><?= h($detail) ?></pre>
    </details>
  <?php endif; ?>
  <p><a class="btn btn-primary" href="<?= h(url('index.php')) ?>">جرب فيديو تاني</a></p>
</section>
<?php require __DIR__ . '/footer.php'; ?>
