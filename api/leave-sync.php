<?php
declare(strict_types=1);

// Never execute remote code. Accept only complete annual calendars with government citations.
function officialDates(int $year, array $record): array {
    if ($year<2026 || $year>2099 || !is_int($record['revision']??null) || $record['revision']<1 ||
        !is_array($record['sources']??null) || !$record['sources'] || !is_array($record['dates']??null) ||
        count($record['dates'])<14 || count($record['dates'])>25)
        throw new UnexpectedValueException('Incomplete calendar');
    foreach ($record['sources'] as $url) {
        if (!is_string($url) || !filter_var($url,FILTER_VALIDATE_URL) ||
            !preg_match('~^https://[a-z0-9.-]+\.gov\.bn/~iD',$url))
            throw new UnexpectedValueException('Missing government source');
    }
    foreach (['01-01','02-23','05-31','07-15','12-25'] as $fixed)
        if (!isset($record['dates'][$fixed])) throw new UnexpectedValueException('Missing fixed holiday');
    $events=[];
    foreach ($record['dates'] as $md=>$title) {
        $raw="$year-$md";
        if (!validDate($raw) || !is_string($title) || !trim($title) || strlen($title)>100)
            throw new UnexpectedValueException('Invalid date or name');
        $day=observedDay($raw);
        $events[$day][$title]=($events[$day][$title]??false) || $raw!==$day;
    }
    $result=[];
    foreach ($events as $day=>$names) {
        $items=[];
        foreach ($names as $name=>$observed) $items[]=$name.($observed?' (observed)':'');
        $result[$day]=implode(' / ',$items);
    }
    return $result;
}

function holidayConflict($day){
    return query("SELECT 1 FROM requests r JOIN users u ON u.id=r.owner
        WHERE r.status='Approved' AND r.start<=? AND r.end>=?
        GROUP BY u.department HAVING sum(r.period & 1)>1 OR sum(r.period & 2)>2",$day,$day)->fetchColumn();
}

function importCalendars(string $json, array $baseline): void {
    global $db;
    $feed=json_decode($json,true,10,JSON_THROW_ON_ERROR);
    if (!is_array($feed) || !$feed) throw new UnexpectedValueException('Empty calendar');
    foreach ($baseline as $md=>$name) $original[2027]["2027-$md"]=$name;
    foreach ($feed as $year=>$unused) {
        if ($year!=2027 && !query('SELECT 1 FROM official_years WHERE year=?',$year)->fetchColumn()) {
            foreach (projectedDates() as $day=>$name) $original[substr($day,0,4)][$day]=$name;
            break;
        }
    }
    $db->exec('BEGIN IMMEDIATE');
    try {
        foreach ($feed as $year=>$record) {
            $new=officialDates($year,$record);
            $previous=query('SELECT * FROM official_years WHERE year=?',$year)->fetch();
            if ($previous && $previous['revision'] >= $record['revision']) continue;
            $old=$previous ? json_decode($previous['dates'],true) : ($original[$year]??[]);
            $current=query('SELECT day,title FROM holidays WHERE day BETWEEN ? AND ?',"$year-01-01","$year-12-31")->fetchAll(PDO::FETCH_KEY_PAIR);
            $manual=query('SELECT day FROM holiday_overrides WHERE day BETWEEN ? AND ?',"$year-01-01","$year-12-31")->fetchAll(PDO::FETCH_COLUMN);
            foreach (array_unique(array_merge(array_keys($old),array_keys($new))) as $day) {
                // Preserve HR changes, including deletions made before synchronization existed.
                if (in_array($day,$manual,true) || ($current[$day]??null)!==($old[$day]??null)) continue;
                if (isset($new[$day])) {
                    query('INSERT OR REPLACE INTO holidays VALUES(?,?)',$day,$new[$day]);
                } else {
                    if (holidayConflict($day))
                        throw new DomainException("Approved leave overlaps on $day");
                    query('DELETE FROM holidays WHERE day=?',$day);
                }
            }
            query('INSERT OR REPLACE INTO official_years VALUES(?,?,?,?,?)',$year,$record['revision'],
                json_encode($new),json_encode($record['sources']),time());
        }
        $db->exec('COMMIT');
    } catch (Throwable $e) {
        $db->exec('ROLLBACK');
        throw $e;
    }
}

function syncCalendars(array $baseline): void {
    global $db;
    $db->exec("CREATE TABLE IF NOT EXISTS official_years(year INTEGER PRIMARY KEY,revision INTEGER,dates TEXT,sources TEXT,updated INTEGER);
        CREATE TABLE IF NOT EXISTS holiday_overrides(day TEXT PRIMARY KEY);
        CREATE TABLE IF NOT EXISTS feed_status(id INTEGER PRIMARY KEY,attempt INTEGER,success INTEGER,error TEXT);
        INSERT OR IGNORE INTO feed_status VALUES(1,0,0,'')");
    if (!query('UPDATE feed_status SET attempt=? WHERE id=1 AND attempt<?',time(),time()-3600)->rowCount()) return;
    try {
        importCalendars(file_get_contents(__DIR__.'/brunei-holidays.json'),$baseline);
        $url='https://raw.githubusercontent.com/hovahyii/maju-lsk/main/api/brunei-holidays.json';
        $options=stream_context_create(['http'=>['timeout'=>4,'follow_location'=>0,'header'=>"User-Agent: MajuLSK-Leave/1.0\r\n"]]);
        $json=@file_get_contents($url,false,$options,0,262144);
        if (!$json) throw new RuntimeException('Feed unavailable');
        importCalendars($json,$baseline);
        query("UPDATE feed_status SET success=?,error='' WHERE id=1",time());
    } catch (Throwable $e) {
        $error=$e instanceof DomainException ? $e->getMessage() : 'Update unavailable. Keeping the last calendar and retrying in one hour.';
        query('UPDATE feed_status SET error=? WHERE id=1',$error);
    }
}


function observedDay(string $day): string {
    $date=new DateTimeImmutable($day);
    return $date->format('N')==='7' ? $date->modify('+1 day')->format('Y-m-d') : $day;
}

function validDate($s){
    return preg_match('/^20\d\d-\d\d-\d\d$/D',$s) && date('Y-m-d',strtotime($s)?:0)===$s;
}

function projectedDates(){
    $fixed = [
        '01-01'=>"New Year's Day", '02-23'=>'National Day',
        '05-31'=>'Royal Brunei Armed Forces Day', '07-15'=>'Sultan’s Birthday',
        '12-25'=>'Christmas Day'
    ];
    $labels = [
        'cny'=>'Chinese New Year', 'isra'=>'Isra’ and Mi’raj',
        'ramadan'=>'First day of Ramadan', 'nuzul'=>'Nuzul Al-Quran',
        'fitri'=>'Hari Raya Aidilfitri', 'adha'=>'Hari Raya Aidiladha',
        'hijrah'=>'Islamic New Year', 'maulud'=>'Maulud Nabi'
    ];
    $calendar = require __DIR__.'/leave-projections.php';
    // PMO circular 4/2025, using original dates before substitution.
    $calendar[2026]='01-17:isra 02-17:cny 02-19:ramadan 03-07:nuzul 03-21:fitri 03-22:fitri 03-23:fitri 05-27:adha 06-17:hijrah 08-25:maulud';
    $dates=[];
    foreach ($calendar as $y=>$events) {
        $items=[];
        foreach ($fixed as $md=>$name) $items[]=[$md,$name];
        foreach (explode(' ',$events) as $entry) {
            [$md,$key]=explode(':',$entry);
            $items[]=[$md,$labels[$key].($y>=2028?' *':'')];
        }
        foreach ($items as [$md,$name]) {
            $raw="$y-$md";
            $day=observedDay($raw);
            // A shared Monday is one day off, even with two holidays.
            $dates[$day][$name]=($dates[$day][$name]??false) || $day!==$raw;
        }
    }
    foreach ($dates as $day=>$names) {
        $titles=[];
        foreach ($names as $name=>$moved) $titles[]=$name.($moved?' (observed)':'');
        $dates[$day]=implode(' / ',$titles);
    }
    return $dates;
}
