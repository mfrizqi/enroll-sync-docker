<?php
$f = fopen($argv[2] ?? 'sample/big.csv', 'w');
fputcsv($f, ['email','first_name','last_name','course_code','role','starts_at','ends_at','status','source_updated_at'], ',', '"', '');
for ($i = 1; $i <= (int) ($argv[1] ?? 200000); $i++) {
    fputcsv($f, ["user$i@example.com",'Ana','Lee','CS'.($i%300),'student','2026-03-11T09:00:00','2026-06-30T17:00:00','active','2026-03-01T10:00:00'], ',', '"', '');
}