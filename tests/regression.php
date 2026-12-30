<?php
// Run from CLI with ext-sockets. No MajorDomo installation or hardware required.
if (PHP_SAPI !== 'cli') exit;
error_reporting(E_ALL);
set_error_handler(function ($level, $message, $file, $line) {
    if (error_reporting() & $level) {
        throw new ErrorException($message, 0, $level, $file, $line);
    }
    return true;
});

class module {
    public $name, $config = [];
    function checkInstalled() {}
    function getConfig() {}
}
require __DIR__.'/../modules/mysensor/mysensor.class.php';
require __DIR__.'/../modules/mysensor/phpMSTcp.php';
require __DIR__.'/../modules/mysensor/phpMSCom.php';

function check($ok, $label) {
    if (!$ok) throw new RuntimeException($label);
    echo "PASS $label\n";
}
function DBSafe($value) { return $value; }
function SQLExec($query) {}
function SQLSelectOne($query) {
    if (strpos($query, 'mssendstack') !== false) return [];
    if (strpos($query, 'msnodeval') !== false) return $GLOBALS['rows']['msnodeval'] ?? [];
    return ['ID'=>1, 'LASTREBOOT'=>1, 'devtype'=>0];
}
function SQLUpdate($table, $row) { $GLOBALS['rows'][$table] = $row; }
function SQLInsert($table, $row) {
    SQLUpdate($table, $row);
    return 1;
}

$ms = new mysensor();
check(msUtf8Encode('Тест') === 'Тест' && msUtf8Encode("caf\xe9") === 'café', 'UTF-8 and Latin-1');
$hex = new IntelHex();
check($hex->Parse(":03000000010203F7\n:00000001FF") && bin2hex($hex->Data) === '010203', 'Intel HEX');
check(bin2hex(crc16('123456789')) === '374b' && crcA001('123456789') === 0x4b37, 'CRC');
foreach ([1=>32, 17=>32, 32=>32, 33=>64, 63=>64] as $len=>$expected) {
    $hex->Data = str_repeat('x', $len);
    $hex->NormalizePage(32);
    check($hex->Data === str_pad(str_repeat('x', $len), $expected, "\xff"), "page padding $len");
}

$server = stream_socket_server('tcp://127.0.0.1:0');
$address = stream_socket_get_name($server, false);
$gate = new MySensorMasterTCP(1, '127.0.0.1', explode(':', $address)[1]);
$gate->subscribe([
    'sendproc'=>[$ms,'doSend'], 'presentation'=>[$ms,'Presentation'],
    'set'=>[$ms,'Set'], 'req'=>[$ms,'Req'], 'internal'=>[$ms,'Internal'],
    'stream'=>[$ms,'Stream']
]);
check($gate->connect(), 'connect');
$peer = stream_socket_accept($server, 2);
stream_set_timeout($peer, 2);
check(trim(fgets($peer)) === '0;0;3;0;14;Gateway startup complete', 'startup');
foreach (['1;1;0;0;6;temp','1;1;1;0;0;22','1;1;2;0;0;','1;255;3;0;11;Test'] as $line) {
    fwrite($peer, "$line\n");
    $gate->proc();
}
check($rows['msnodesens']['INFO'] === 'temp', 'presentation');
check($rows['msnodeval']['VAL'] === '22', 'set');
check($rows['mssendstack']['MESSAGE'] === '22', 'req');
check($rows['msnodes']['SKETCH'] === 'Test', 'internal');
fwrite($peer, "1;1;1;");
$gate->proc();
fwrite($peer, "0;0;23\r\n1;1;1\n1;1;1;0;0;Тест;42\n");
$gate->proc();
check($rows['msnodeval']['VAL'] === '23', 'split line');
$gate->proc();
check($rows['msnodeval']['VAL'] === '23', 'ignore incomplete header');
$gate->proc();
check($rows['msnodeval']['VAL'] === 'Тест;42', 'UTF-8 payload with delimiter');

fwrite($peer, "1;255;3;0;26;2\n1;255;3;0;22;1\n");
$gate->proc();
check($rows['mssendstack']['GID'] === 1 && $rows['mssendstack']['SUBTYPE'] === '27'
    && $rows['mssendstack']['MESSAGE'] === '1', 'registration response');
$gate->proc();
check(isset($rows['msnodes']['HEARTBEAT']), 'heartbeat');
$ms->node_bins[1][1] = ['data'=>str_repeat('x', 32)];
fwrite($peer, "1;0;4;0;2;000101000100\n");
$gate->proc();
check(trim(fgets($peer)) === '1;0;4;0;3;000101000100'.str_repeat('78', 16), 'firmware block');

fclose($peer);
fclose($server);
$gate->alivetime = -1;
check(!$gate->proc(), 'reconnect refused');
check($gate->proc() && !$gate->send(1,1,1,0,0,'x'), 'closed socket during retry delay');
$server = stream_socket_server('tcp://127.0.0.1:0');
$gate->port = explode(':', stream_socket_get_name($server, false))[1];
$gate->alivetime = 16000;
sleep(5);
check($gate->proc(), 'automatic reconnect');
$peer = stream_socket_accept($server, 2);
stream_set_timeout($peer, 2);
check(trim(fgets($peer)) === '0;0;3;0;14;Gateway startup complete', 'startup after reconnect');
$gate->disconnect();
$gate->disconnect();
fclose($peer);
fclose($server);
