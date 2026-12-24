<?php
declare(strict_types=1);
date_default_timezone_set('Asia/Brunei');
ini_set('display_errors','0');
umask(0077);
$cli = PHP_SAPI === 'cli';
$dir = getenv('MAJU_LEAVE_DIR') ?: '/home/majul764/leave-private';
if ($cli && !is_dir($dir)) mkdir($dir,0700,true);
if (!$cli) {
    header('Cache-Control: no-store');
    header('X-Robots-Tag: noindex');
    header("Content-Security-Policy: default-src 'self'; frame-ancestors 'none'; form-action 'self'; base-uri 'none'");
}
if (!$cli && !is_file("$dir/team.sqlite")) {
    http_response_code(503);
    exit('Leave portal setup pending. Please contact HR.');
}
$db = new PDO("sqlite:$dir/team.sqlite");
$db->exec('PRAGMA busy_timeout=5000');
function query($sql,...$args){
    global $db;
    $q=$db->prepare($sql);
    $q->execute($args);
    return $q;
}
function validateNewPassword(string $password): void {
    if (strlen($password)>72 || str_contains($password,"\0") || !preg_match('/\A.{8,}\z/us',$password))
        throw new DomainException('Use at least 8 characters and no more than 72 bytes for your password.');
}
function account($name,$login,$password,$hr=0){
    validateNewPassword($password);
    if (!$name || strlen($name)>80 || !preg_match('/^[a-z0-9@._-]{2,100}$/iD',$login))
        throw new DomainException('Enter a name and a valid username.');
    if (!query('INSERT OR IGNORE INTO users(name,login,hash,hr) VALUES(?,?,?,?)',$name,$login,password_hash($password,PASSWORD_DEFAULT),$hr)->rowCount())
        throw new DomainException('That username is taken.');
}
if ($cli) {
    $db->exec("CREATE TABLE IF NOT EXISTS users(id INTEGER PRIMARY KEY,name TEXT,login TEXT UNIQUE COLLATE NOCASE,hash TEXT,hr INTEGER);
    CREATE TABLE IF NOT EXISTS requests(id INTEGER PRIMARY KEY,owner INTEGER,start TEXT,end TEXT,kind TEXT,status TEXT DEFAULT 'Pending',manager INTEGER);
    CREATE TABLE IF NOT EXISTS attempts(ip TEXT,stamp INTEGER)");
    if ($argc!==3) exit("Usage: php leave.php 'Manager name' username (password via stdin)\n");
    account($argv[1],$argv[2],rtrim(fgets(STDIN),"\r\n"),1);
    if($db->query('PRAGMA user_version')->fetchColumn())
        query("UPDATE users SET department='HR' WHERE id=?",$db->lastInsertId());
    exit("Manager created\n");
}
require_once __DIR__.'/api/leave-sync.php';
// Upgrade existing installations under a write lock.
if (!$db->query('PRAGMA user_version')->fetchColumn()) {
    $db->exec('BEGIN IMMEDIATE');
    if (!$db->query('PRAGMA user_version')->fetchColumn()) {
        $db->exec("ALTER TABLE users ADD COLUMN department TEXT COLLATE NOCASE NOT NULL DEFAULT 'General';
            UPDATE users SET department='HR' WHERE hr=1;
            CREATE TABLE allowances(employee INTEGER, year TEXT, days INTEGER, PRIMARY KEY(employee,year));
            PRAGMA user_version=1");
    }
    $db->exec('COMMIT');
}
$db->exec('CREATE TABLE IF NOT EXISTS holidays(day TEXT PRIMARY KEY, title TEXT NOT NULL)');
$brunei2027 = [
    '01-01' => "New Year's Day",
    '01-06' => 'Isra’ and Mi’raj',
    '02-06' => 'Chinese New Year',
    '02-08' => 'First day of Ramadan *',
    '02-23' => '43rd National Day',
    '02-24' => 'Nuzul Al-Quran *',
    '03-10' => 'Hari Raya Aidilfitri *',
    '03-11' => 'Hari Raya Aidilfitri *',
    '03-12' => 'Hari Raya Aidilfitri *',
    '05-17' => 'Hari Raya Aidiladha *',
    '05-31' => 'Royal Brunei Armed Forces Day',
    '06-07' => 'Islamic New Year (observed)',
    '07-15' => "Sultan’s 81st Birthday",
    '08-16' => 'Maulud Nabi (observed)',
    '12-25' => 'Christmas Day',
    '12-27' => 'Isra’ and Mi’raj (observed)',
];
// PMO Circular 4/2026. Import once so HR can move or remove dates permanently.
if ((int)$db->query('PRAGMA user_version')->fetchColumn() < 3) {
    $db->exec('BEGIN IMMEDIATE');
    if ((int)$db->query('PRAGMA user_version')->fetchColumn() < 2) {
        foreach ($brunei2027 as $date => $title) {
            query('INSERT OR IGNORE INTO holidays(day,title) VALUES(?,?)',"2027-$date",$title);
        }
    } elseif ((int)$db->query('PRAGMA user_version')->fetchColumn() === 2) {
        // Move only the original imported entries for the Monday–Saturday workweek.
        foreach ([
            ['2027-01-02', "New Year's Day (observed)", '2027-01-01', "New Year's Day"],
            ['2027-03-13', 'Hari Raya Aidilfitri (observed) *', '2027-03-12', 'Hari Raya Aidilfitri *'],
        ] as [$old, $title, $new, $replacement]) {
            if (query('DELETE FROM holidays WHERE day=? AND title=?', $old, $title)->rowCount()) {
                query('INSERT OR IGNORE INTO holidays(day,title) VALUES(?,?)', $new, $replacement);
            }
        }
    }
    $db->exec('PRAGMA user_version=3');
    $db->exec('COMMIT');
}


// Seed once for the full booking horizon, including requests spanning New Year.
// The existing 2027 import already uses the company's Sunday-only rule.
if ((int)$db->query('PRAGMA user_version')->fetchColumn() < 4) {
    $db->exec('BEGIN IMMEDIATE');
    if ((int)$db->query('PRAGMA user_version')->fetchColumn() < 4) {
        foreach (projectedDates() as $day=>$title) query('INSERT OR IGNORE INTO holidays VALUES(?,?)',$day,$title);
        $db->exec('PRAGMA user_version=4');
    }
    $db->exec('COMMIT');
}
function workingDays($start,$end){
    global $holidays;
    if ($end<$start) return 0;
    $first=new DateTimeImmutable($start);
    $length=$first->diff(new DateTimeImmutable($end))->days+1;
    $count=$length-intdiv($length+(int)$first->format('N')-1,7);
    foreach($holidays as $day=>$title){
        if($day>=$start && $day<=$end && date('N',strtotime($day))!='7') $count--;
    }
    return $count;
}
$db->sqliteCreateFunction('working_days','workingDays',2);
// Bit masks let a full day overlap either half, but AM and PM never overlap.
const PERIODS=[1=>'Morning (AM)',2=>'Afternoon (PM)',3=>'Full day'];
function leaveDays($start,$end,$period){
    return workingDays($start,$end)*($period==3 ? 1 : 0.5);
}
function settings($employee,$year){
    $dept=trim(field('department'));
    $days=field('days');
    if ($dept==='' || strlen($dept)>60 || !preg_match('/^[0-9]{1,3}$/D',$days) || (int)$days>366)
        throw new DomainException('Enter a department and 0–366 annual leave days.');
    if(query("SELECT 1 FROM requests a JOIN requests b ON a.start<=b.end AND a.end>=b.start
        JOIN users u ON u.id=b.owner JOIN users moving ON moving.id=a.owner
        WHERE a.owner=? AND b.owner<>a.owner AND u.department=? AND moving.department<>u.department AND (a.period & b.period)>0
        AND a.status='Approved' AND b.status='Approved' AND working_days(max(a.start,b.start,?),min(a.end,b.end))>0 AND b.end>=?", $employee,$dept,date('Y-m-d'),date('Y-m-d'))->fetchColumn())
        throw new DomainException('Department change would cause a conflict with approved leave.');
    if(!query('UPDATE users SET department=? WHERE id=?',$dept,$employee)->rowCount())
        throw new DomainException('Unknown employee.');
    query('INSERT OR REPLACE INTO allowances VALUES(?,?,?)',$employee,$year,(int)$days);
}
function departmentClashes($manager, $request=null){
    $rows=query("SELECT a.id AS pending, b.id AS other, u.name, b.status,
        max(a.start,b.start) AS first, min(a.end,b.end) AS last, (a.period & b.period) AS overlap
        FROM requests a JOIN users applicant ON applicant.id=a.owner
        JOIN users u ON u.department=applicant.department AND u.id<>a.owner
        JOIN requests b ON b.owner=u.id AND b.start<=a.end AND b.end>=a.start AND (a.period & b.period)>0
        WHERE a.status='Pending' AND a.owner<>? AND b.status IN ('Approved','Pending')
        AND (? IS NULL OR a.id=?) ORDER BY a.id,b.id",$manager,$request,$request);
    $clashes=[];
    foreach ($rows as $row) {
        $days=leaveDays($row['first'],$row['last'],$row['overlap']);
        if (!$days) continue;
        $from=new DateTimeImmutable($row['first']);
        $to=new DateTimeImmutable($row['last']);
        while (!workingDays($from->format('Y-m-d'),$from->format('Y-m-d'))) $from=$from->modify('+1 day');
        while (!workingDays($to->format('Y-m-d'),$to->format('Y-m-d'))) $to=$to->modify('-1 day');
        $range=$from->format('j M Y').($from==$to?'':' – '.$to->format('j M Y'));
        if ($row['overlap']!=3) $range.=' · '.PERIODS[$row['overlap']];
        $clashes[$row['pending']][$row['other']]=$row['name'].' · '.$row['status'].' · '.$range.' ('.$days.' working '.($days===1?'day':'days').')';
    }
    return $clashes;
}
if ((int)$db->query('PRAGMA user_version')->fetchColumn() < 5) {
    $db->exec('BEGIN IMMEDIATE');
    if ((int)$db->query('PRAGMA user_version')->fetchColumn() < 5) {
        $db->exec('ALTER TABLE requests ADD COLUMN reason TEXT');
        $db->exec('PRAGMA user_version=5');
    }
    $db->exec('COMMIT');
}
if ((int)$db->query('PRAGMA user_version')->fetchColumn() < 6) {
    $db->exec('BEGIN IMMEDIATE');
    if ((int)$db->query('PRAGMA user_version')->fetchColumn() < 6) {
        $db->exec('ALTER TABLE requests ADD COLUMN decline_reason TEXT');
        $db->exec('PRAGMA user_version=6');
    }
    $db->exec('COMMIT');
}
if ((int)$db->query('PRAGMA user_version')->fetchColumn() < 7) {
    $db->exec('BEGIN IMMEDIATE');
    if ((int)$db->query('PRAGMA user_version')->fetchColumn() < 7) {
        $db->exec('ALTER TABLE requests ADD COLUMN period INTEGER NOT NULL DEFAULT 3 CHECK(period=3 OR (period IN (1,2) AND start=end))');
        $db->exec('PRAGMA user_version=7');
    }
    $db->exec('COMMIT');
}
session_name('majuLeave');
session_start(['cookie_httponly'=>true,'cookie_secure'=>PHP_SAPI!=='cli-server','cookie_samesite'=>'Strict','use_strict_mode'=>true]);
if (time()-($_SESSION['seen']??0)>3600) $_SESSION=[];
$_SESSION['seen']=time();
$_SESSION['token']??=bin2hex(random_bytes(32));
$id=$_SESSION['id']??0;
$me=query('SELECT id,name,hr,department FROM users WHERE id=?',$id)->fetch();

if ($me) {
    syncCalendars($brunei2027);
}
$today=date('Y-m-d');
$month=$_GET['month']??'';
if (!is_string($month)||!preg_match('/^20\d\d-(0[1-9]|1[012])$/D',$month)) $month=date('Y-m');
$year=substr($month,0,4);
$official=$me?query('SELECT * FROM official_years WHERE year=?',$year)->fetch():false;
$kinds=['Annual','Medical','Emergency','Unpaid','Other'];
function field($key){return is_string($_POST[$key]??null)?$_POST[$key]:'';}
function h($s){return htmlspecialchars((string)$s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function form($action){
    echo '<form method="post"><input type="hidden" name="token" value="'.h($_SESSION['token']).'"><input type="hidden" name="action" value="'.$action.'">';
}

if ($_SERVER['REQUEST_METHOD']==='POST'){
    if (!hash_equals($_SESSION['token'],field('token'))) {http_response_code(403);exit('Session expired. Reload the page.');}
    $action=field('action');
    $login=trim(field('login'));
    $password=field('password');
    $msg='';
    try {
        $db->exec('BEGIN IMMEDIATE');
        $holidays=query('SELECT day,title FROM holidays')->fetchAll(PDO::FETCH_KEY_PAIR);
        if ($action==='login'){
            $ip=$_SERVER['REMOTE_ADDR'];
            query('DELETE FROM attempts WHERE stamp<?',time()-300);
            if (query('SELECT count(*) FROM attempts WHERE ip=?',$ip)->fetchColumn()>=15)
                throw new DomainException('Too many attempts. Try again in five minutes.');
            $user=query('SELECT * FROM users WHERE login=?',$login)->fetch();
            if (!$user || !password_verify($password,$user['hash'])){
                query('INSERT INTO attempts VALUES(?,?)',$ip,time());
                $_SESSION['error']='Check your username and password.';
            } else {
                session_regenerate_id(true);
                $_SESSION=['id'=>$user['id'],'seen'=>time()];
            }
        } elseif (!$me) throw new DomainException('Please sign in.');
        elseif ($action==='logout'){
            $_SESSION=[];
            session_regenerate_id(true);
        } elseif ($action==='profile' && $me['hr']){
            $name=trim(field('name'));
            if (strlen($name)>80 || !preg_match('/\p{L}/u',$name) || preg_match('/\p{C}/u',$name))
                throw new DomainException('Enter your full name using up to 80 bytes.');
            query('UPDATE users SET name=? WHERE id=? AND hr=1',$name,$id);
            $msg='Display name updated.';
        } elseif ($action==='staff' && $me['hr']){
            account(trim(field('name')),$login,$password);
            settings($db->lastInsertId(),$year);
            $msg='Staff account created.';
        } elseif ($action==='settings' && $me['hr']){
            settings(field('employee'),$year);
            $msg='Department and allowance saved.';
        } elseif ($action==='password' && password_verify(field('old'),query('SELECT hash FROM users WHERE id=?',$id)->fetchColumn())){
            validateNewPassword($password);
            query('UPDATE users SET hash=? WHERE id=?',password_hash($password,PASSWORD_DEFAULT),$id);
            $msg='Password updated.';
        } elseif ($me['hr'] && in_array($action,['holiday','removeHoliday'],true)){
            $day=field('day');
            if (!validDate($day)) throw new DomainException('Choose a valid holiday date.');
            if ($action==='holiday'){
                $original=$day;
                $day=observedDay($original);
                $title=trim(field('title'));
                if ($title==='' || strlen($title)>100) throw new DomainException('Enter a holiday name up to 100 bytes.');
                if ($original!==$day && isset($holidays[$day]))
                    throw new DomainException("Monday $day is already a holiday. Edit that Monday to change its label.");
                query('INSERT OR REPLACE INTO holidays VALUES(?,?)',$day,$title);
                $msg=$day===$original?'Public holiday saved. Leave totals updated.':"Sunday holiday observed on Monday $day. Leave totals updated.";
            } else {
                if(date('N',strtotime($day))!='7' && holidayConflict($day))
                    throw new DomainException('Removing this holiday would create overlapping approved leave.');
                query('DELETE FROM holidays WHERE day=?',$day);
                $msg='Holiday removed. Leave totals updated.';
            }
            query('INSERT OR IGNORE INTO holiday_overrides VALUES(?)',$day);
            $month=substr($day,0,7);
        } elseif ($action==='apply'){
            $a=field('start'); $b=field('end'); $kind=field('kind');
            $period=$_POST['period']??'3';
            if (!in_array($period,['1','2','3'],true))
                throw new DomainException('Choose full days, morning or afternoon.');
            $period=(int)$period;
            if ($period!==3) {
                if ($b!=='' && $b!==$a) throw new DomainException('A half-day request must be for one date.');
                $b=$a;
            }
            $reason=trim(str_replace(["\r\n","\r"],"\n",field('reason')));
            if (!preg_match('/[^\p{Z}\p{C}]/u',$reason) || !preg_match('/\A.{1,1000}\z/us',$reason))
                throw new DomainException('Enter a reason for leave of up to 1,000 characters.');
            if (!validDate($a)||!validDate($b)||$a<$today||$b<$a||!in_array($kind,$kinds,true))
                throw new DomainException('Choose a valid leave type and date range starting today or later.');
            if (!workingDays($a,$b)) throw new DomainException('Select at least one working day.');
            if(query("SELECT id FROM requests WHERE start<=? AND end>=? AND owner=? AND (period & ?)>0 AND status IN ('Pending','Approved') AND working_days(max(start,?),min(end,?))>0",$b,$a,$id,$period,$a,$b)->fetchColumn())
                throw new DomainException('You already have pending or approved leave during this time.');
            query('INSERT INTO requests(owner,start,end,kind,reason,period) VALUES(?,?,?,?,?,?)',$id,$a,$b,$kind,$reason,$period);
            $month=substr($a,0,7);
            $msg='Request sent to HR.';
        } elseif ($me['hr'] && in_array($action,['Approved','Declined'],true)){
            $r=query("SELECT * FROM requests WHERE id=? AND status='Pending' AND owner<>?",field('request'),$id)->fetch();
            if(!$r) throw new DomainException('This request is unavailable for review.');
            if($action==='Approved' && !workingDays($r['start'],$r['end']))
                throw new DomainException('No working days remain in this request. Please decline it.');
            if($action==='Approved'){
                $current=departmentClashes($id,$r['id'])[$r['id']]??[];
                if ($current && field('reviewed_clashes')!==hash('sha256',serialize($current)))
                    throw new DomainException('Department leave has changed. Check the clash warning before approving again.');
            }
            $note=null;
            if ($action==='Declined') {
                $text=trim(str_replace(["\r\n","\r"],"\n",field('decline_reason')));
                if (!preg_match('/\A.{0,1000}\z/us',$text))
                    throw new DomainException('Keep the reason for declining within 1,000 characters.');
                if (preg_match('/[^\p{Z}\p{C}]/u',$text)) $note=$text;
            }
            query('UPDATE requests SET status=?,manager=?,decline_reason=? WHERE id=?',$action,$id,$note,$r['id']);
            $month=substr($r['start'],0,7);
            $msg="Request ".strtolower($action).".";
        } else throw new DomainException('Action denied. Check your permissions or current password.');
        $db->exec('COMMIT');
        $_SESSION['message']=$msg;
    } catch (DomainException $e){
        $db->exec('ROLLBACK');
        $_SESSION['error']=$e->getMessage();
    }
    header("Location: leave.php?month=$month",true,303);
    exit;
}
$first=strtotime("$month-01");
$prev=date('Y-m',strtotime('-1 month',$first));
$next=date('Y-m',strtotime('+1 month',$first));
function passwordInput(){
    echo '<label>New password<input type="password" name="password" minlength="8" maxlength="72" required autocomplete="new-password" placeholder="8 characters minimum"></label>';
}
?>
<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Staff leave · Maju LSK Group</title><link rel="stylesheet" href="leave.css?v=5"><script defer src="leave.js?v=11"></script></head>
<body><header><nav><strong>MAJU LSK <span> / &nbsp; Staff portal</span></strong>
<?php if($me): form('logout'); ?><span><?=h($me['name'])?> · <?=$me['hr']?'HR manager':'Staff'?></span> <button class="light">Sign out</button></form><?php endif ?></nav></header>
<main>
<?php foreach(['error','message'] as $key){if(!empty($_SESSION[$key])) echo '<p role="alert" class="'.$key.'">'.h($_SESSION[$key]).'</p>'; unset($_SESSION[$key]);} ?>
<?php if(!$me): ?>
<section class="login"><small>STAFF LEAVE</small><h1>Sign in</h1>
<?php form('login'); ?>
<label>Username<input name="login" autocomplete="username" required></label>
<label>Password<input type="password" name="password" autocomplete="current-password" required></label>
<button>Sign in</button></form><p>Contact HR for your staff account.</p></section>
<?php else:
$holidays=query('SELECT day,title FROM holidays ORDER BY day')->fetchAll(PDO::FETCH_KEY_PAIR);
$bookings=query("SELECT start,end,period,name,department,department=? AS sameDept FROM requests JOIN users ON users.id=owner WHERE status='Approved' AND start<=? AND end>=?",$me['department'],date('Y-m-t',$first),"$month-01")->fetchAll();
?>
<?php
// Each allocation applies from its year until HR sets a newer one.
// Usage below is always calculated independently for the displayed year.
$people=query("SELECT u.id,u.name,u.department,a.days,a.year AS allocation_year FROM users u
    LEFT JOIN allowances a ON a.employee=u.id AND a.year=(
        SELECT MAX(prior.year) FROM allowances prior WHERE prior.employee=u.id AND prior.year<=?
    )
    WHERE u.id=? OR ?='1' ORDER BY u.department,u.name",$year,$id,(string)$me['hr'])->fetchAll();
$stats=[];
foreach($people as $person) $stats[$person['id']]=['Annual'=>0,'Approved'=>0,'Pending'=>0];
foreach(query("SELECT owner,kind,status,start,end,period FROM requests WHERE status IN ('Pending','Approved')
    AND kind IN ('Annual','Unpaid') AND start<=? AND end>=? AND (owner=? OR ?='1')","$year-12-31","$year-01-01",$id,(string)$me['hr']) as $leave){
    if($leave['kind']==='Annual' && $leave['status']==='Pending') continue;
    $from=max($leave['start'],"$year-01-01");
    $to=min($leave['end'],"$year-12-31");
    $key=$leave['kind']==='Annual'?'Annual':$leave['status'];
    $stats[$leave['owner']][$key]+=leaveDays($from,$to,$leave['period']);
}
function balances($person){
    global $stats,$year;
    $s=$stats[$person['id']];
    $remaining=$person['days']===null?'Not set':($person['days']-$s['Annual']).' days';
    $total=$s['Approved']+$s['Pending'];
    $renewal=$person['allocation_year']!==null && $person['allocation_year']<$year
        ? '<br>Renewed from '.$person['allocation_year'].' allocation' : '';
    echo '<div class="balances"><div>Annual leave left<strong>'.$remaining.'</strong>'.$s['Annual'].' approved · '.($person['days']??'—').' allocated'.$renewal.'</div>
    <div>Unpaid leave applied<strong>'.$total.' days</strong>'.$s['Approved'].' approved · '.$s['Pending'].' pending</div></div>';
}
function settingsInputs($person=[]){
    global $year;
    ?>
    <label>Department<input required name="department" list="departments" maxlength="60" value="<?=h($person['department']??'')?>"></label>
    <label>Annual allowance for <?=$year?><input name="days" type="number" min="0" max="366" required value="<?=h($person['days']??'')?>"></label>
    <p>This allocation repeats each January until a later year's allocation takes effect.</p>
    <?php
}
?>
<small><?=h($me['department'])?> · <?=$year?></small><h1>Leave calendar</h1>
<?php $clashes=$me['hr']?departmentClashes($id):[]; if($clashes): ?>
<p role="alert"><strong>Department clash</strong> · <a href="#review"><?=count($clashes)?> pending <?=count($clashes)===1?'request overlaps':'requests overlap'?> other leave. Review now</a></p>
<?php endif ?>
<section><h2>My leave · <?=$year?></h2>
<?php foreach($people as $person) if($person['id']==$id) balances($person); ?>
<p>Annual leave renews on 1 January. Unused days do not carry over.</p>
<p>Monday–Saturday count as working days. Sundays and public holidays are excluded. Declined requests are excluded.</p>
<?php if($me['hr']): ?>
<details><summary>Team balances &amp; departments · <?=$year?></summary>
<datalist id="departments"><?php foreach(array_unique(array_column($people,'department')) as $dept): ?><option value="<?=h($dept)?>"><?php endforeach ?></datalist>
<?php foreach($people as $person): ?>
<h3><?=h($person['name'])?> · <?=h($person['department'])?></h3>
<?php balances($person); ?>
<details><summary>Edit department &amp; allowance</summary><?php form('settings'); ?>
<input type="hidden" name="employee" value="<?=$person['id']?>">
<?php settingsInputs($person); ?><button>Save changes</button></form></details>
<?php endforeach ?></details><?php endif ?></section>
<div class="layout"><div>
<section><div class="bar"><h2><?=date('F Y',$first)?></h2><a href="leave.php">Today</a><a aria-label="Previous month" href="?month=<?=$prev?>">‹</a><a aria-label="Next month" href="?month=<?=$next?>">›</a></div>
<div class="grid">
<?php foreach(['Mon','Tue','Wed','Thu','Fri','Sat','Sun'] as $day) echo "<b>$day</b>";
$offset=date('N',$first)-1;
for($i=1-$offset;$i<=date('t',$first);$i++){
    if($i<1){echo '<div></div>';continue;}
    $d=sprintf('%s-%02d',$month,$i);
    if(isset($holidays[$d]) || ($offset+$i)%7===0){
        $holiday=isset($holidays[$d]);
        echo '<button disabled class="'.($holiday?'holiday':'sunday').'">'. $i.'<span>'.h($holidays[$d]??'Off').'</span></button>';
        continue;
    }
    $teamAway=false;
    $names='';
    foreach($bookings as $booking){
        if($booking['start']>$d || $booking['end']<$d) continue;
        if($booking['sameDept']) $teamAway=true;
        $slot=[1=>'AM · ',2=>'PM · ',3=>''][$booking['period']];
        $names.='<span>'.$slot.h($booking['name']).' · '.h($booking['department']).'</span>';
    }
    echo '<button data-date="'.$d.'" class="'.($d===$today?'today ':'').($teamAway?'booked':'').'" '.($d<$today?'disabled':'').'>'.$i.$names.'</button>';
} ?>
</div><p><i></i> Green shows approved leave in your department. You can still apply. Gold marks public holidays.</p>

<?php if ($official): ?><p>* Dates may change following official announcements.</p><?php elseif ($year>=2028): ?><p>* Projected lunar date. Leave totals use this date until HR updates it.</p><?php endif ?>
</section>
<?php foreach($me['hr']?['Review requests','My requests']:['My requests'] as $title):
$review=$title==='Review requests';
$rows=query('SELECT requests.*,name,department FROM requests JOIN users ON owner=users.id WHERE '.($review?"status='Pending' AND owner<>?":"owner=?").' ORDER BY id DESC',$id)->fetchAll(); ?>
<section id="<?=$review?'review':'mine'?>"><h2><?=$title?></h2>
<?php if(!$rows) echo '<p>'.($review?'No requests waiting for review.':'No requests yet.').'</p>';
foreach($rows as $r): ?>
<div class="row"><div><strong><?=$review?h($r['name']).' · '.h($r['department']).' · ':''?><?=h($r['kind'])?></strong><br><?=date('j M Y',strtotime($r['start']))?><?=$r['start']===$r['end']?' · '.PERIODS[$r['period']]:' – '.date('j M Y',strtotime($r['end']))?><br><?=leaveDays($r['start'],$r['end'],$r['period'])?> working day(s)
<?php if ($r['reason']!==null): ?><div class="reason"><strong>Reason for leave</strong><br><?=h($r['reason'])?></div><?php endif ?>
<?php $warnings=$review?($clashes[$r['id']]??[]):[]; if($warnings): ?>
<div class="reason" role="alert"><strong>Same department clash</strong><?php foreach($warnings as $warning): ?><br><?=h($warning)?><?php endforeach ?></div>
<?php endif ?>
<?php if (!$review && $r['status']==='Declined' && $r['decline_reason']!==null): ?>
<div class="reason"><strong>Why HR declined this request</strong><br><?=h($r['decline_reason'])?></div>
<?php endif ?></div>
<?php if($review): ?>
<form method="post">
<input type="hidden" name="token" value="<?=$_SESSION['token']?>">
<input type="hidden" name="request" value="<?=$r['id']?>">
<?php if($warnings): ?><input type="hidden" name="reviewed_clashes" value="<?=hash('sha256',serialize($warnings))?>"><?php endif ?>
<label>Reason for declining (optional)<textarea name="decline_reason" rows="2" maxlength="1000" placeholder="Shared with the applicant only if declined"></textarea></label>
<button name="action" value="Approved"><?=$warnings?'Approve despite clash':'Approve'?></button> <button class="light" name="action" value="Declined">Decline</button>
</form>
<?php else: ?><mark class="<?=$r['status']?>"><?=$r['status']?></mark><?php endif ?></div>
<?php endforeach ?></section><?php endforeach ?></div>
<aside><section><h2>Apply for leave</h2><p>Choose full days or half of one working day. For a mix of both, submit separate requests.</p>
<?php form('apply'); ?>
<label>Leave type<select name="kind"><?php foreach($kinds as $k) echo "<option>$k</option>";?></select></label>
<label>Duration<select name="period"><option value="3">Full day(s)</option><option value="1">Morning (AM) · 0.5 day</option><option value="2">Afternoon (PM) · 0.5 day</option></select></label>
<label><span id="start-label">First day</span><input type="date" name="start" min="<?=$today?>" required></label>
<label>Last day<input type="date" name="end" min="<?=$today?>" required></label>
<label>Reason for leave (required)<textarea name="reason" rows="3" maxlength="1000" required aria-describedby="reason-help"></textarea></label>
<p id="reason-help">Only you and HR can see this. A brief explanation is enough.</p>
<output id="count" data-holidays="<?=h(json_encode(array_keys($holidays)))?>"></output><button>Send request →</button></form></section>
<?php if($me['hr']): ?><section><h2>Public holidays</h2><p>Brunei holidays are added automatically. Only Sundays move to Monday. Saving an existing working date changes its holiday name.</p>
<?php $status=query('SELECT * FROM feed_status')->fetch(); ?>
<p><?= $status['success']?'Feed checked '.date('j M Y, H:i',$status['success']).' (Brunei)':'Awaiting first online check' ?></p>
<?php if($status['error']): ?><p class="error"><?=h($status['error'])?></p><?php endif ?>
<?php if($official): ?><p>Government sources for <?=$year?></p>
<?php foreach(json_decode($official['sources'],true) as $n=>$source): ?>
<p><a href="<?=h($source)?>" target="_blank" rel="noopener">Announcement <?=$n+1?></a></p>
<?php endforeach; elseif($year>=2028): ?><p>* Estimated dates pending an official announcement.</p><?php endif ?>
<?php $listed=false; foreach($holidays as $day=>$title):
if(substr($day,0,4)!==$year) continue;
$listed=true; form('removeHoliday'); ?>
<input type="hidden" name="day" value="<?=$day?>">
<p><strong><?=date('j M',strtotime($day))?></strong> · <?=h($title)?></p><button class="light">Remove holiday</button></form>
<?php endforeach; if(!$listed) echo '<p>No holidays added yet.</p>'; ?></section>
<details><summary>My display name</summary><?php form('profile'); ?>
<label>Full name<input name="name" required maxlength="80" value="<?=h($me['name'])?>"></label>
<button>Save display name</button></form></details>
<details><summary>Add staff account</summary><?php form('staff'); ?>
<label>Full name<input name="name" required></label><label>Username<input name="login" required></label><?php settingsInputs(); passwordInput(); ?><button>Create account</button></form></details><?php endif ?>
<details><summary>Change password</summary><?php form('password'); ?><label>Current password<input type="password" name="old" required></label><?php passwordInput(); ?><button>Update password</button></form></details>
</aside></div><?php endif ?></main></body></html>
