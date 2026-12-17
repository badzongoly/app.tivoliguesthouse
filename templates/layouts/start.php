<?php require_once __DIR__.'/context.php'; ?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?=access_h($layoutTitle ?? 'Workspace')?> · Tivoli Guesthouse</title><link rel="stylesheet" href="<?=access_h(access_url('assets/css/access.css'))?>"><?php if(($layoutPage ?? '')==='expenses'):?><link rel="stylesheet" href="<?=access_h(workspace_asset_url('assets/css/expenses.css'))?>"><?php endif?>
<?php if (in_array($layoutPage ?? '', ['account','users','hr'], true)): ?>
<script src="<?=access_h(workspace_asset_url('assets/js/passwords.js'))?>" defer></script>
<?php endif ?>
<?php require __DIR__.'/head.php';?></head><body class="app-page"><?php require dirname(__DIR__).'/partials/sidebar.php';?><div class="content"><?php require dirname(__DIR__).'/partials/navtop.php';?><main id="workspace-main" class="app-workspace" tabindex="-1">
