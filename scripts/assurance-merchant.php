<?php
declare(strict_types=1);

use Tivoli\Assurance\MerchantService;
use Tivoli\Assurance\MerchantStatement;

if (PHP_SAPI!=='cli') exit(1);
if (array_slice($argv,1)!==['--test','--import-synthetic']
    || getenv('TIVOLI_ASSURANCE_MERCHANT_INTAKE')!=='synthetic') {
    fwrite(STDERR,"Synthetic intake is disabled or the command is invalid.\n");
    exit(2);
}
putenv('TIVOLI_TEST_MODE=1');
require dirname(__DIR__).'/bootstrap/security.php';
try {
    $statement = stream_get_contents(STDIN,MerchantStatement::MAX_BYTES+1);
    if ($statement===false) throw new RuntimeException('No input.');
    MerchantStatement::parse($statement);
    $configured = getenv('TIVOLI_FINANCE_OWNER_USER_ID');
    if ($configured===false) $configured = access_config()['finance_owner_user_id'] ?? null;
    $actor = filter_var($configured,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    if (!$actor) throw new RuntimeException('No designated owner.');
    $result = (new MerchantService(access_service()))->import($actor,$statement);
    echo json_encode($result,JSON_THROW_ON_ERROR)."\n";
} catch (Throwable $e) {
    fwrite(STDERR,"Synthetic statement not accepted. Check access, isolation, period, row identities and control totals.\n");
    exit(1);
}
