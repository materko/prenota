<?php
/** Test: kedy sa posiela pripomienka. Spustenie: sh dev/wp.sh eval-file /dev-scripts/tests/f5-reminder.php */
use Rezervacie\Mailer;
use Rezervacie\Settings;
use Rezervacie\Db;
$ok   = function ( $c, $m ) { echo ( $c ? '  OK   ' : '  FAIL ' ) . $m . "\n"; };
$orig = Settings::all();
$set  = function ( array $s ) use ( $orig ) { Settings::save( array_merge( $orig, $s ) ); };
$at   = fn( string $s ) => Db::ts( $s );
$b    = fn( int $sent ) => array( 'start_at' => '2027-03-10 14:00:00', 'reminder_sent' => $sent );
$set( array( 'reminder_mode' => 'hours', 'reminder_hours' => 24, 'reminder2' => 0 ) );
$ok( 0 === Mailer::reminder_due( $b( 0 ), $at( '2027-03-09 13:59:00' ) ), 'hodiny: 24 h 1 min vopred ešte nie' );
$ok( 1 === Mailer::reminder_due( $b( 0 ), $at( '2027-03-09 14:00:00' ) ), 'hodiny: presne 24 h vopred áno' );
$ok( 0 === Mailer::reminder_due( $b( 1 ), $at( '2027-03-10 13:00:00' ) ), 'hodiny: druhá sa neposiela, keď je vypnutá' );
$set( array( 'reminder_mode' => 'days', 'reminder_days' => 1, 'reminder_time' => '08:00', 'reminder2' => 1, 'reminder2_hours' => 2 ) );
$ok( 0 === Mailer::reminder_due( $b( 0 ), $at( '2027-03-09 07:59:00' ) ), 'dni: deň vopred 7:59 ešte nie' );
$ok( 1 === Mailer::reminder_due( $b( 0 ), $at( '2027-03-09 08:00:00' ) ), 'dni: deň vopred 8:00 áno' );
$ok( 0 === Mailer::reminder_due( $b( 1 ), $at( '2027-03-10 11:59:00' ) ), 'opakovanie: 2 h 1 min pred termínom ešte nie' );
$ok( 2 === Mailer::reminder_due( $b( 1 ), $at( '2027-03-10 12:00:00' ) ), 'opakovanie: 2 h pred termínom áno' );
$ok( 0 === Mailer::reminder_due( $b( 2 ), $at( '2027-03-10 13:00:00' ) ), 'opakovanie: tretia sa neposiela' );
$ok( 2 === Mailer::reminder_due( $b( 0 ), $at( '2027-03-10 12:30:00' ) ), 'neskorá rezervácia: len jedna pripomienka' );
$ok( 0 === Mailer::reminder_due( $b( 0 ), $at( '2027-03-10 14:00:00' ) ), 'po začiatku termínu nič' );
$set( array( 'reminder_mode' => 'days', 'reminder_days' => 0, 'reminder_time' => 'xx', 'reminder2' => 0 ) );
$ok( 1 === Mailer::reminder_due( $b( 0 ), $at( '2027-03-10 08:00:00' ) ) && 0 === Mailer::reminder_due( $b( 0 ), $at( '2027-03-10 07:00:00' ) ), 'dni = 0 a neplatný čas: v deň termínu o 8:00' );
Settings::save( $orig );
