<?php
require __DIR__ . '/../plugin/includes/class-report-reader.php';
require __DIR__ . '/../plugin/includes/class-ppc-audit.php';
require __DIR__ . '/../plugin/includes/class-xlsx-writer.php';
$dir = sys_get_temp_dir() . '/ecomify-test'; @mkdir( $dir );

// Search term report (Amazon column names), 2 dates.
$h = array('Date','Portfolio name','Currency','Campaign Name','Ad Group Name','Retailer','Country','Targeting','Match Type','Customer Search Term','Impressions','Clicks','Click-Thru Rate (CTR)','Cost Per Click (CPC)','Spend','7 Day Total Sales ','Total Advertising Cost of Sales (ACOS) ','Total Return on Advertising Spend (ROAS)','7 Day Total Orders (#)','7 Day Total Units (#)','7 Day Conversion Rate');
$data = array(
 array('Nov 01, 2026','','USD','SP - Auto - Garlic','Auto','Amazon','US','*','-','ginger grater',3200,63,'1.9%','$1.13','$71.40','$0.00','','0',0,0,'0%'),
 array('Nov 30, 2026','','USD','SP - Auto - Garlic','Auto','Amazon','US','*','-','garlic mincer',9000,140,'1.5%','$1.26','$176.20','$598.50','29%','3.4',15,15,'10%'),
 array('Nov 15, 2026','','USD','SP - Broad - Garlic','Broad','Amazon','US','garlic press','BROAD','potato masher',2000,48,'2%','$1.15','$55.20','$0.00','','0',0,0,'0%'),
 array('Nov 15, 2026','','USD','SP - Broad - Garlic','Broad','Amazon','US','garlic press','BROAD','garlic crusher',4000,96,'2%','$1.27','$121.80','$359.10','34%','2.9',9,9,'9%'),
 array('Nov 15, 2026','','USD','SP - Exact - Garlic','Exact','Amazon','US','garlic press','EXACT','garlic press',15000,212,'1.4%','$1.50','$318.40','$960.00','33%','3',24,24,'11%'),
 array('Nov 15, 2026','','USD','SP - Auto - Garlic','Auto','Amazon','US','*','-','b0competxx',900,26,'2%','$1.15','$29.90','$0.00','','0',0,0,'0%'),
 array('Nov 15, 2026','','USD','SP - Broad - Garlic','Broad','Amazon','US','mincer tool','BROAD','mincer tool',3000,60,'2%','$1.10','$66.00','$79.80','82%','1.2',2,2,'3%'),
);
Ecomify_Xlsx_Writer::write( "$dir/Sponsored_Products_Search_term_report.xlsx", 'Sponsored Product Search Term R', array_merge( array( $h ), $data ) );

// Bulk file.
$bh = array('Product','Entity','Operation','Campaign ID','Ad Group ID','Portfolio ID','Ad ID','Keyword ID','Product Targeting ID','Campaign Name','Ad Group Name','Campaign Name (Informational only)','Ad Group Name (Informational only)','Start Date','State','Daily Budget','SKU','Ad Group Default Bid','Bid','Keyword Text','Match Type','Targeting Type','Impressions','Clicks','Spend','Sales','Orders');
$b = array(
 array('Sponsored Products','Campaign','','111','','','','','','SP - Auto - Garlic','','SP - Auto - Garlic','','20260101','enabled',50,'','','','','','Auto',12000,229,277.5,598.5,15),
 array('Sponsored Products','Ad Group','','111','211','','','','','','Auto','SP - Auto - Garlic','Auto','','enabled','','','0.9','','','','',0,0,0,0,0),
 array('Sponsored Products','Campaign','','112','','','','','','SP - Broad - Garlic','','SP - Broad - Garlic','','20260101','enabled',40,'','','','','','Manual',9000,204,243,438.9,11),
 array('Sponsored Products','Ad Group','','112','212','','','','','','Broad','SP - Broad - Garlic','Broad','','enabled','','','1.0','','','','',0,0,0,0,0),
 array('Sponsored Products','Keyword','','112','212','','','k1','','','','SP - Broad - Garlic','Broad','','enabled','','','',1.35,'garlic press','broad','',0,0,0,0,0),
 array('Sponsored Products','Keyword','','112','212','','','k2','','','','SP - Broad - Garlic','Broad','','enabled','','','',1.10,'mincer tool','broad','',0,0,0,0,0),
);
Ecomify_Xlsx_Writer::write( "$dir/bulk-a1b2c3.xlsx", 'Sponsored Products Campaigns', array_merge( array( $bh ), $b ) );

// Placement CSV.
file_put_contents( "$dir/Placement.csv", "Campaign Name,Placement,Impressions,Clicks,Spend,7 Day Total Sales,7 Day Total Orders (#)\nSP - Exact - Garlic,Top of Search on-Amazon,5000,100,150,700,12\nSP - Exact - Garlic,Other on-Amazon,9000,112,168.4,260,12\n" );

$audit = new Ecomify_PPC_Audit( array( 'target_acos' => 25, 'min_spend' => 15, 'min_orders' => 3 ) );
foreach ( array( 'Sponsored_Products_Search_term_report.xlsx', 'bulk-a1b2c3.xlsx', 'Placement.csv' ) as $f ) {
	$audit->add_file( $f, Ecomify_Report_Reader::read( "$dir/$f", $f ) );
}
$r = $audit->run();
echo json_encode( array( 'files' => $r['files'], 'kpis' => $r['kpis'], 'issues' => $r['issues'] ), JSON_PRETTY_PRINT ), "\n";
echo "negatives: ", json_encode( array_column( $r['negatives'], 'term' ) ), "\n";
echo "harvest: ", json_encode( array_column( $r['harvest'], 'term' ) ), "\n";
echo "bids: ", json_encode( array_map( fn($b)=>$b['target'].' '.$b['current_bid'].'->'.$b['new_bid'], $r['bids'] ) ), "\n";
echo "placements: ", json_encode( $r['placements'] ), "\n";
$rows = $audit->bulk_negative_rows( $r['negatives'] );
echo "bulk rows: ", json_encode( $rows ), "\n";
$check = Ecomify_Report_Reader::read( "$dir/bulk-a1b2c3.xlsx", 'x.xlsx' ); echo "roundtrip sheets: ", implode(',', array_keys($check['sheets'])), " rows ", count(reset($check['sheets'])['rows']), "\n";
