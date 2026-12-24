<?php
if (PHP_SAPI!=='cli') exit;
require __DIR__.'/../api/leave-sync.php';
$db=new PDO('sqlite::memory:');
function query($sql,...$args){
    global $db;
    $q=$db->prepare($sql);
    $q->execute($args);
    return $q;
}
function check($test){if(!$test) throw new Exception('Calendar test failed');}
$db->exec("CREATE TABLE holidays(day TEXT PRIMARY KEY,title TEXT);
CREATE TABLE holiday_overrides(day TEXT PRIMARY KEY);
CREATE TABLE official_years(year INTEGER PRIMARY KEY,revision INTEGER,dates TEXT,sources TEXT,updated INTEGER);
CREATE TABLE requests(owner INTEGER,start TEXT,end TEXT,status TEXT,period INTEGER DEFAULT 3);
CREATE TABLE users(id INTEGER,department TEXT)");
$json=file_get_contents(__DIR__.'/../api/brunei-holidays.json');
$feed=json_decode($json,true,10,JSON_THROW_ON_ERROR);
foreach($feed as $year=>$record) officialDates($year,$record);
check(observedDay('2027-01-01')==='2027-01-01');
check(observedDay('2027-01-02')==='2027-01-02');
check(observedDay('2027-06-06')==='2027-06-07');
foreach(projectedDates() as $day=>$name) query('INSERT INTO holidays VALUES(?,?)',$day,$name);
$fixture=[2027=>$feed[2027]];
$fixture[2027]['dates']['02-08']='Test';
importCalendars(json_encode($fixture),[]);
$db->exec("UPDATE holidays SET title='HR' WHERE day='2027-01-01'");
unset($fixture[2027]['dates']['02-08']);
$fixture[2027]['dates']['02-09']='Updated';
$fixture[2027]['revision']++;
importCalendars(json_encode($fixture),[]);
check(query("SELECT title FROM holidays WHERE day='2027-01-01'")->fetchColumn()==='HR');
check(!query("SELECT title FROM holidays WHERE day='2027-02-08'")->fetchColumn());
check(query("SELECT title FROM holidays WHERE day='2027-02-09'")->fetchColumn()==='Updated');
$db->exec("INSERT INTO users VALUES(1,'IT'),(2,'IT');
INSERT INTO requests(owner,start,end,status) VALUES(1,'2027-02-09','2027-02-10','Approved'),(2,'2027-02-08','2027-02-09','Approved')");
unset($fixture[2027]['dates']['02-09']);
$fixture[2027]['dates']['02-10']='Moved';
$fixture[2027]['revision']++;
try {importCalendars(json_encode($fixture),[]);check(false);} catch(DomainException $e){}
check(query("SELECT title FROM holidays WHERE day='2027-02-09'")->fetchColumn()==='Updated');
echo "Holiday feed and conflict tests passed\n";
