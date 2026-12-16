<?php
return static function (PDO $db): void {
    $column = $db->prepare("SELECT data_type, is_nullable, column_default, extra
        FROM information_schema.columns
        WHERE table_schema = DATABASE() AND table_name = ? AND column_name = 'active'");
    foreach (['security_user_roles', 'security_role_privileges'] as $table) {
        $column->execute([$table]);
        $definition = $column->fetch(PDO::FETCH_NUM);
        if (!$definition) {
            $db->exec("ALTER TABLE `$table` ADD COLUMN active TINYINT NOT NULL DEFAULT 1");
            continue;
        }
        [$type, $nullable, $default, $extra] = $definition;
        if ($type !== 'tinyint' || $nullable !== 'NO' || (string)$default !== '1' || $extra !== '') {
            throw new RuntimeException("Unexpected definition of $table.active. Inspect before continuing.");
        }
    }
};
