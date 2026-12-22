<?php /** The remove form for one installed module. @var string $name @var \RealmForge\Core\Csrf $csrf */ ?>
<details>
    <summary>Remove</summary>
    <form method="post" action="/admin/modules/<?= e($name) ?>/uninstall">
        <?= $csrf->field() ?>
        <p>Its settings and players' preferences are deleted. What should happen to its own tables (<code>mod_<?= e($name) ?>_...</code>)?</p>
        <label class="choice"><input type="radio" name="data" value="keep" checked> Keep them, for installing it again later</label>
        <label class="choice"><input type="radio" name="data" value="drop"> Drop them</label>
        <label class="choice"><input type="checkbox" name="confirm" value="1"> I understand that dropped tables cannot be recovered</label>
        <button type="submit" class="secondary">Remove <?= e($name) ?></button>
    </form>
</details>
