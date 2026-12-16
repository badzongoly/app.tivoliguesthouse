<?php
if(PHP_SAPI!=='cli')exit(1);putenv('TIVOLI_TEST_MODE=1');require dirname(__DIR__,2).'/bootstrap/stays.php';
$r=access_service()->repo;if((int)$r->run('SELECT @@port')->fetchColumn()!==3307||$r->run('SELECT DATABASE()')->fetchColumn()!=='tivoli_auth_test'||$r->run('SELECT marker FROM security_test_marker')->fetchColumn()!=='synthetic-auth-only-v1')exit(2);
$tag=bin2hex(random_bytes(7));$r->run("INSERT INTO extras(name,price,active,stock_qty) VALUES(?,1,1,48)",['Synthetic count HTTP '.$tag]);$extra=(int)$r->db->lastInsertId();$r->run("INSERT INTO stay_extra_settings(extra_id,category,tracked,low_stock) VALUES(?,'General',1,0)",[$extra]);
$r->run("INSERT INTO extras(name,price,active,stock_qty) VALUES(?,1,1,0)",['Synthetic count HTTP second '.$tag]);
$secondExtra=(int)$r->db->lastInsertId();
$r->run("INSERT INTO stay_extra_settings(extra_id,category,tracked,low_stock) VALUES(?,'General',1,0)",[$secondExtra]);
$r->run("INSERT INTO users(name,email,password_hash,role) VALUES(?,?,?,'admin')",['Synthetic count other admin','stockadmin-'.$tag.'@example.invalid',password_hash('Synthetic Stock Passphrase 123!',PASSWORD_BCRYPT)]);$admin=(int)$r->db->lastInsertId();$r->run('INSERT INTO security_accounts(user_id,must_change_password) VALUES(?,0)',[$admin]);$r->run("INSERT INTO security_user_roles(user_id,role_id) SELECT ?,id FROM security_roles WHERE name='admin'",[$admin]);file_put_contents(dirname(__DIR__,2).'/.local-setup/stock-count-http-fixture.json',json_encode(['extra'=>$extra,'second_extra'=>$secondExtra,'admin_email'=>'stockadmin-'.$tag.'@example.invalid']));
