<?php require __DIR__.'/layouts/start.php'; ?>
<div class="app-page-heading-row">
    <div>
        <p class="app-eyebrow">SETTINGS</p>
        <h1>OpenClaw</h1>
        <p>Share the Daily Summary with OpenClaw. It can read totals only, with no guest or staff details and no permission to change records.</p>
    </div>
</div>
<?php require __DIR__.'/partials/settings-nav.php'; ?>
<?php if ($error): ?><p class="error" role="alert"><?=access_h($error)?></p><?php endif ?>
<?php if ($notice): ?><p class="notice" role="status"><?=access_h($notice)?></p><?php endif ?>
<section class="card" aria-labelledby="access-heading">
    <h2 id="access-heading">Daily Summary Access</h2>
    <?php if (!$keyStatus['installed']): ?>
        <p>Access is off. Complete the server setup before creating a key.</p>
    <?php else:
        $hasKey = $keyStatus['has_key'];
        $active = $keyStatus['active'];
        $action = $hasKey ? 'rotate' : 'issue';
        $label = $hasKey ? 'Replace Key' : 'Create Key';
        $confirmation = $hasKey
            ? 'The old key will stop working immediately. Save the new file and update the connector.'
            : 'Anyone with the downloaded key can read Daily Summary totals for any available date. Keep the file private.';
    ?>
        <p><strong><?=$active ? 'Active' : ($hasKey ? 'Inactive' : 'Off')?></strong>
            <?php if ($hasKey && $keyStatus['expires_at']): ?>
                · Key expiry <?=access_h(display_date($keyStatus['expires_at']))?> UTC
            <?php endif ?>
        </p>
        <?php if (!$keyStatus['enabled']): ?><p>Daily Summary access is disabled on this server.</p><?php endif ?>
        <?php if ($keyStatus['enabled'] || $hasKey): ?>
        <p>Each key lasts 90 days. Replace it before it expires to keep reports available.</p>
        <p>Save <strong>tivoli-openclaw.key</strong> in a private folder outside the website. Only the connector needs this file. Never paste the key into a chat.</p>
        <form method="post" action="hr-settings.php?section=openclaw" id="openclaw-key">
            <input type="hidden" name="csrf" value="<?=access_h(access_csrf())?>">
            <input type="hidden" name="operation_key" value="<?=access_h($keyStatus['operation_key'])?>">
            <label for="current_password">Current Tivoli Password</label>
            <div class="password">
                <input id="current_password" name="current_password" type="password" autocomplete="current-password" required>
                <button type="button" class="secondary" data-password-toggle="current_password" aria-pressed="false" aria-label="Show password">Show</button>
            </div>
            <p class="settings-actions">
                <?php if ($keyStatus['enabled']): ?>
                    <button type="submit" name="action" value="<?=$action?>" data-confirm="<?=access_h($confirmation)?>"><?=$label?></button>
                <?php endif ?>
                <?php if ($hasKey): ?>
                    <button type="submit" class="secondary" name="action" value="revoke"
                            data-confirm="OpenClaw will lose access immediately. You will need a new key to reconnect.">Revoke Access</button>
                <?php endif ?>
            </p>
        </form>
        <p class="settings-help">The key downloads once. After downloading, refresh the status below. If you lose the file, replace the key.</p>
        <a href="hr-settings.php?section=openclaw" class="button secondary">Refresh Status</a>
        <script>
            // A file download leaves this page open. Clear the password after the browser has collected the POST fields.
            document.getElementById('openclaw-key').addEventListener('submit', event => {
                const form = event.currentTarget;
                form.addEventListener('formdata', () => {
                    form.elements.namedItem('current_password').value = '';
                    form.hidden = true;
                }, {once: true});
            });
        </script>
        <?php endif ?>
    <?php endif ?>
</section>
<?php require __DIR__.'/layouts/end.php'; ?>
