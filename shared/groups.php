<?php
require_once __DIR__ . '/../modules/shared/boot.php';
$groups = array_values(array_filter(shared_groups_of($conn, $user_id), fn($g) => empty($g['is_direct'])));
$csrf = csrf_token();

ef_page_start(['title' => 'Groups', 'sub' => 'Trips, rent, family and friends', 'mode' => 's', 'active' => 'grp', 'user' => $user]);
?>
<?= shared_invites_html($conn, $user_id, ef_url('shared/action.php'), csrf_field()) ?>
<div class="G2">
  <?php shared_panel('Your groups', 'users', $groups ? (count($groups) === 1 ? t('1 group') : t('%d groups', count($groups))) : 'No groups yet'); ?>
    <?php if ($groups): ?>
    <div class="glist">
      <?php foreach ($groups as $gr): ?>
      <a class="grow" href="<?= e(ef_url('shared/group.php?id=' . (int) $gr['id'])) ?>">
        <span class="gi"><?= ef_icon(shared_icon_key($gr['icon']), '#1d4ed8') ?></span>
        <span class="gn"><b><?= e($gr['name']) ?></b><small><?= e((int) $gr['member_count'] === 1 ? t('1 member') : t('%d members', (int) $gr['member_count'])) ?><?= $gr['my_role'] === 'owner' ? ' · ' . e(t('owner')) : '' ?></small></span>
        <span class="sec-ch" aria-hidden="true"></span>
      </a>
      <?php endforeach; ?>
    </div>
    <?php else: ?>
      <p class="k" style="padding:12px 0"><?= e(t('You are not in any group yet. Create one, or open an invite link a friend sent you.')) ?></p>
    <?php endif; ?>
  <?php shared_panel_end(); ?>

  <?php shared_panel('Create a group', 'pl', 'Give it a name and pick an icon'); ?>
    <form method="POST" action="<?= e(ef_url('shared/action.php')) ?>" autocomplete="off">
      <?= csrf_field() ?>
      <input type="hidden" name="do" value="create">
      <div class="fl"><label for="gname"><?= e(t('Group name')) ?></label><input class="inp" id="gname" type="text" name="name" maxlength="60" placeholder="<?= e(t('e.g. Murree Trip')) ?>" required></div>
      <div class="fl"><label><?= e(t('Icon')) ?></label>
        <div class="icopick">
          <?php foreach (shared_icons() as $key => $label): ?>
          <label title="<?= e($label) ?>"><input type="radio" name="icon" value="<?= e($key) ?>" aria-label="<?= e($label) ?>"<?= $key === 'users' ? ' checked' : '' ?>><span><?= ef_icon($key) ?></span></label>
          <?php endforeach; ?>
        </div></div>
      <button class="btn" type="submit" style="width:100%;padding:14px"><?= e(t('Create group')) ?></button>
    </form>
  <?php shared_panel_end(); ?>
</div>
<?php shared_panel('Split Book', 'book', 'People without an account'); ?>
  <p class="k" style="padding:4px 0 10px"><?= e(t('Keep track of people who have no account: write their names, add bills with a description and split them.')) ?></p>
  <a class="btn sm o" href="<?= e(ef_url('shared/khata.php')) ?>"><?= e(t('Open split book')) ?></a>
<?php shared_panel_end(); ?>
<?php ef_page_end(['mode' => 's', 'active' => 'grp']);
