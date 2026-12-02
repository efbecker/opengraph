<?php
// Minimal Zabbix JSON-RPC mock for local development/testing of the proxy.
//   php -S 127.0.0.1:8081 tools/dev/mock-zabbix.php      (API token: "devtoken")
header('Content-Type: application/json');
$req = json_decode(file_get_contents('php://input'), true) ?: [];
$m = $req['method'] ?? '';
$p = $req['params'] ?? [];
$id = $req['id'] ?? 1;
$out = fn ($r) => exit(json_encode(['jsonrpc' => '2.0', 'result' => $r, 'id' => $id]));
$err = fn ($msg) => exit(json_encode(['jsonrpc' => '2.0', 'error' => ['code' => -32602, 'message' => 'Invalid params.', 'data' => $msg], 'id' => $id]));
if ($m === 'apiinfo.version') $out('7.0.5');
$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
if ($m === 'user.login') { ($p['username'] ?? '') === 'Admin' && ($p['password'] ?? '') === 'zabbix' ? $out('sess-' . md5('x')) : $err('Incorrect user name or password'); }
if (!in_array($auth, ['Bearer devtoken', 'Bearer sess-' . md5('x')], true)) $err('Not authorized.');
$hosts = [];
for ($i = 1; $i <= 12; $i++) $hosts[] = ['hostid' => (string) (10000 + $i), 'host' => "srv-$i", 'name' => "Servidor $i", 'status' => '0', 'maintenance_status' => $i === 7 ? '1' : '0',
  'interfaces' => [['type' => '1', 'ip' => "10.0.0.$i", 'dns' => '', 'available' => $i === 4 ? '2' : ($i === 9 ? '0' : '1'), 'error' => '']]];
$items = [
  ['itemid' => '20001', 'name' => 'CPU utilization', 'key_' => 'system.cpu.util', 'units' => '%', 'value_type' => '0', 'base' => 45, 'amp' => 30],
  ['itemid' => '20002', 'name' => 'Memory utilization', 'key_' => 'vm.memory.utilization', 'units' => '%', 'value_type' => '0', 'base' => 70, 'amp' => 10],
  ['itemid' => '20003', 'name' => 'Space utilization /', 'key_' => 'vfs.fs.size[/,pused]', 'units' => '%', 'value_type' => '0', 'base' => 88, 'amp' => 3],
  ['itemid' => '20004', 'name' => 'Interface eth0: Bits received', 'key_' => 'net.if.in[eth0]', 'units' => 'bps', 'value_type' => '3', 'base' => 6.5e8, 'amp' => 3e8],
  ['itemid' => '20005', 'name' => 'Interface eth0: Bits sent', 'key_' => 'net.if.out[eth0]', 'units' => 'bps', 'value_type' => '3', 'base' => 1.8e8, 'amp' => 1e8],
  ['itemid' => '20006', 'name' => 'System uptime', 'key_' => 'system.uptime', 'units' => 'uptime', 'value_type' => '3', 'base' => 1234567, 'amp' => 0],
];
$val = fn ($it, $t) => round($it['base'] + sin($t / 600) * $it['amp'] * .6 + (crc32((string) $t . $it['itemid']) % 1000 / 1000 - .5) * $it['amp'], 2);
switch ($m) {
  case 'hostgroup.get': $out([['groupid' => '2', 'name' => 'Linux servers'], ['groupid' => '4', 'name' => 'Network']]);
  case 'host.get': $out(array_slice($hosts, 0, (int) ($p['limit'] ?? 1000)));
  case 'item.get':
    $now = time(); $r = [];
    foreach ($items as $it) {
      if (!empty($p['itemids']) && !in_array($it['itemid'], (array) $p['itemids'], true)) continue;
      $r[] = ['itemid' => $it['itemid'], 'name' => $it['name'], 'key_' => $it['key_'], 'units' => $it['units'], 'value_type' => $it['value_type'],
        'lastvalue' => (string) $val($it, $now), 'prevvalue' => (string) $val($it, $now - 60), 'lastclock' => (string) $now, 'hostid' => '10001', 'status' => '0', 'state' => '0', 'error' => '',
        'hosts' => [['hostid' => '10001', 'host' => 'srv-1', 'name' => 'Servidor 1']]];
    }
    $out($r);
  case 'history.get': case 'trend.get':
    $r = []; $step = $m === 'trend.get' ? 3600 : 60;
    foreach ($items as $it) {
      if (!in_array($it['itemid'], (array) ($p['itemids'] ?? []), true)) continue;
      for ($t = (int) $p['time_from'] - ((int) $p['time_from'] % $step); $t <= ($p['time_till'] ?? time()); $t += $step) {
        $r[] = $m === 'trend.get' ? ['itemid' => $it['itemid'], 'clock' => (string) $t, 'value_avg' => (string) $val($it, $t), 'value_min' => '0', 'value_max' => '0']
          : ['itemid' => $it['itemid'], 'clock' => (string) $t, 'value' => (string) $val($it, $t)];
      }
    }
    $out($r);
  case 'trigger.get':
    $t = [['triggerid' => '30001', 'description' => 'Servidor 4 is unavailable by ICMP', 'priority' => '5', 'lastchange' => (string) (time() - 600), 'value' => '1', 'comments' => '', 'url' => '', 'hosts' => [['hostid' => '10004', 'name' => 'Servidor 4']]],
      ['triggerid' => '30002', 'description' => 'High CPU utilization (over 90% for 5m)', 'priority' => '4', 'lastchange' => (string) (time() - 3000), 'value' => '1', 'comments' => '', 'url' => '', 'hosts' => [['hostid' => '10002', 'name' => 'Servidor 2']]],
      ['triggerid' => '30003', 'description' => 'Disk space is low (used > 85%)', 'priority' => '2', 'lastchange' => (string) (time() - 90000), 'value' => '1', 'comments' => '', 'url' => '', 'hosts' => [['hostid' => '10001', 'name' => 'Servidor 1']]]];
    $min = (int) ($p['min_severity'] ?? 0);
    $out(array_values(array_filter($t, fn ($x) => (int) $x['priority'] >= $min)));
}
$err("Method $m not mocked");
