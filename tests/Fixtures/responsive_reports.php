<?php
declare(strict_types=1);
// Render the actual report filters with synthetic values and no database or application bootstrap.
if (PHP_SAPI !== 'cli') exit(2);
require dirname(__DIR__,2).'/src/Repository/OwnerReports.php';
function access_h(mixed $v):string {return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function access_url(string $path=''):string {return 'http://127.0.0.1:8099/'.$path;}
function access_csrf():string {return 'synthetic';}
function display_date(mixed $v):string {return '17/12/2026';}
function access_service():never {throw new LogicException('No database in a layout fixture.');}

$_SERVER['SCRIPT_NAME']='/owner_reports.php';
$view=$argv[1]??'daily';
if (!in_array($view,['daily','cash','monthly'],true)) exit(2);
$user=['id'=>1,'name'=>'Sample Workspace','role'=>'admin','must_change_password'=>true];
$layoutPage='owner-reports';
$layoutTitle='Dashboard';
parse_str($argv[2]??'', $query);
$filters=\Tivoli\Repository\OwnerReports::filters($query+['view'=>$view],new DateTimeImmutable('2026-12-17',new DateTimeZone('Africa/Accra')));
$expenseCorrectionAttention=$purchaseCorrectionAttention=$guestChargeAttention=$correctionAttention=
    $payrollAttention=$housekeepingAttention=$stockCountAttention=$purchaseAttention=$handoverAttention=$departureIncidentCount=0;
$error='Select a valid report period.';
$data=[];
require dirname(__DIR__,2).'/templates/owner-reports.php';
