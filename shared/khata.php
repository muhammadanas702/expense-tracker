<?php
require_once __DIR__ . '/../modules/shared/boot.php';
$books = khata_books_of($conn, $user_id);
$mine = count(array_filter($books, fn($b) => (int) $b['owner_id'] === $user_id));
ef_page_start(['title' => 'Split Book', 'sub' => 'Keep track of people who have no account', 'mode' => 's', 'active' => 'khata', 'user' => $user]);
?>
<div class="G2">
  <?php shared_panel('Your split books', 'book', $books ? (count($books) === 1 ? t('1 book') : t('%d books', count($books))) : 'No split book yet'); ?>
    <?php if ($books): ?>
    <div class="glist">
      <?php foreach ($books as $b): ?>
      <a class="grow" href="<?= e(ef_url('shared/khata-book.php?id=' . (int) $b['id'])) ?>">
        <span class="gi"><?= ef_icon('book', '#1d4ed8') ?></span>
        <span class="gn"><b><?= e($b['name']) ?></b><small><?= e((int) $b['people'] === 1 ? t('1 person') : t('%d people', (int) $b['people'])) ?> · <?= e((int) $b['bills'] === 1 ? t('1 bill') : t('%d bills', (int) $b['bills'])) ?><?= (int) $b['owner_id'] !== $user_id ? ' · ' . e(t('shared by %s', $b['owner_name'])) : '' ?></small></span>
        <span class="sec-ch" aria-hidden="true"></span>
      </a>
      <?php endforeach; ?>
    </div>
    <?php else: ?>
      <p class="k" style="padding:12px 0"><?= e(t('A split book is a private record book. Write the names of people who have no account, add their bills with a description and split them, and see who owes what.')) ?></p>
    <?php endif; ?>
  <?php shared_panel_end(); ?>

  <?php shared_panel('Start a split book', 'pl', 'Give it a name, then add people inside'); ?>
    <form method="POST" action="<?= e(ef_url('shared/khata-action.php')) ?>" autocomplete="off">
      <?= csrf_field() ?>
      <input type="hidden" name="do" value="create">
      <div class="fl"><label for="kname"><?= e(t('Split Book name')) ?></label><input class="inp" id="kname" type="text" name="name" maxlength="60" placeholder="<?= e(t('e.g. Shop customers, Hostel mess')) ?>" required></div>
      <div class="fl"><label for="kcur"><?= e(t('Currency')) ?></label><select class="inp" id="kcur" name="currency" required><?= currency_select_options('PKR') ?></select></div>
      <button class="btn" type="submit" style="width:100%;padding:14px"<?= $mine >= KHATA_MAX_BOOKS ? ' disabled' : '' ?>><?= e(t('Create split book')) ?></button>
    </form>
  <?php shared_panel_end(); ?>
</div>
<?php ef_page_end(['mode' => 's', 'active' => 'khata']);
