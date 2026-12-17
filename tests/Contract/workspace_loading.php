<?php
declare(strict_types=1);
// Render the actual shared shell with a synthetic actor, no application connection or real session.
namespace Tivoli\Service {
    final class FinanceService {
        public static int $checks=0;
        public function canPostLate(int $actor):bool { ++self::$checks; return $actor===1; }
    }
    final class OwnerExceptionService {
        public function owner(int $actor):bool { return (new FinanceService())->canPostLate($actor); }
    }
}
namespace Tivoli\Assurance {
    final class ReportService {
        public function allowed(int $actor):bool { return $actor===1; }
    }
}
namespace Tivoli\Repository {
    final class StaffChatRepository {
        public static bool $installed=true;
        public function installed():bool { return self::$installed; }
        public function staffName(int $actor,int $version):string { return 'Synthetic'; }
        public function unread(int $actor):int { return 7; }
    }
}
namespace {
    use Tivoli\Repository\StaffChatRepository;
    use Tivoli\Service\FinanceService;
    if (PHP_SAPI!=='cli') exit(2);
    function access_url(string $path=''):string { return '/demo/'.$path; }
    function access_csrf():string { return 'synthetic'; }
    function access_h(mixed $v):string { return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }
    function access_service():object {
        return (object)['repo'=>new class {
            public function run(string $query,array $params):self {
                if (!str_starts_with($query,'SELECT r.name FROM security_user_roles')) throw new LogicException('Unexpected read');
                return $this;
            }
            public function fetchAll(int $mode):array { return ['admin']; }
            public function privileges(int $actor):array { return ['reports.view','hr.salary','bookings.manage','dashboard.view']; }
        }];
    }
    function checkLayout(bool $pass,string $label):void {
        if (!$pass) throw new RuntimeException($label);
        echo "PASS $label\n";
    }
    function shellFixture(string $page,string $layoutPage='',int $actor=1,bool $locked=false):string {
        FinanceService::$checks=0;
        $_SERVER['SCRIPT_NAME']='/demo/'.$page;
        $user=['id'=>$actor,'name'=>'Test <person>','must_change_password'=>$locked];
        ob_start();
        require dirname(__DIR__,2).'/templates/layouts/start.php';
        require dirname(__DIR__,2).'/templates/layouts/end.php';
        return ob_get_clean();
    }
    $normal=shellFixture('occupancy.php');
    checkLayout(str_contains($normal,'Check-In &amp; Occupancy') && str_contains($normal,'Test &lt;person&gt;')
        && str_contains($normal,'data-chat-unread') && str_contains($normal,'/demo/staff-chat.php')
        && str_contains($normal,'/demo/owner-exceptions.php') && str_contains($normal,'/demo/revenue-assurance.php')
        && str_contains($normal,'Payroll &amp; Payslips'),'Original owner navigation, labels and chat badge');
    foreach (['app','confirmations','workspace-tabs','form-returns'] as $name) {
        checkLayout(substr_count($normal,'assets/js/'.$name.'.js?v=')===1,$name.' loaded and versioned exactly once');
    }
    $checks=FinanceService::$checks;
    $other=shellFixture('users.php','users',2);
    checkLayout(str_contains($other,'My Payslips') && !str_contains($other,'/demo/owner-exceptions.php')
        && !str_contains($other,'/demo/revenue-assurance.php'),'Other administrator keeps ordinary links');
    $account=shellFixture('change-password.php','account',1,true);
    checkLayout(!str_contains($account,'data-chat-unread') && !str_contains($account,'/demo/owner-exceptions.php')
        && str_contains($account,'temporary password'),'Locked session keeps restricted navigation');
    $chat=shellFixture('staff-chat.php','staff-chat');
    checkLayout(str_contains($chat,'assets/js/staff-chat.js?v=') && str_contains($chat,'assets/css/staff-chat.css?v='),
        'Conversation assets on chat page');
    StaffChatRepository::$installed=false;
    $unavailable=shellFixture('dashboard.php');
    checkLayout(!str_contains($unavailable,'data-chat-unread') && !str_contains($unavailable,'staff-chat.js'),
        'No conversation or badge when unavailable');
    checkLayout($checks===1,'Reuse the owner decision in the sidebar');
    checkLayout(!str_contains($normal,'staff-chat.js') && !str_contains($normal,'passwords.js'),
        'No conversation or password form scripts in the occupancy shell');
    foreach ([$account,$other,shellFixture('staff.php','hr'),shellFixture('hr-settings.php','hr')] as $html) {
        checkLayout(substr_count($html,'assets/js/passwords.js?v=')===1,'Password controls retained on account, access and HR pages');
    }
}
