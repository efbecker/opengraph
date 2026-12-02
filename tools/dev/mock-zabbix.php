<?php
// Minimal Zabbix JSON-RPC mock for local development/testing of the proxy.
//   php -S 127.0.0.1:8081 tools/dev/mock-zabbix.php      (API token: "devtoken")
//
// Besides the generic "Linux servers" hosts it ships a "VDC_DEMO" host group with a
// NetFlow link and a FortiGate whose item names match the built-in Grafana-derived
// dashboard templates (NOC NetFlow, KPI Firewall Fortinet, Central de Alertas).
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

$groups = [['groupid' => '2', 'name' => 'Linux servers'], ['groupid' => '4', 'name' => 'Network'], ['groupid' => '10', 'name' => 'VDC_DEMO'], ['groupid' => '11', 'name' => 'VDC_OUTRO']];
$hosts = [];
for ($i = 1; $i <= 12; $i++) $hosts[] = ['hostid' => (string) (10000 + $i), 'host' => "srv-$i", 'name' => "Servidor $i", 'status' => '0', 'maintenance_status' => $i === 7 ? '1' : '0', 'groupid' => '2',
  'interfaces' => [['type' => '1', 'ip' => "10.0.0.$i", 'dns' => '', 'available' => $i === 4 ? '2' : ($i === 9 ? '0' : '1'), 'error' => '']]];
$hosts[] = ['hostid' => '10101', 'host' => 'DEMO_LINK', 'name' => 'DEMO_LINK', 'status' => '0', 'maintenance_status' => '0', 'groupid' => '10', 'interfaces' => [['type' => '2', 'ip' => '10.10.0.1', 'dns' => '', 'available' => '1', 'error' => '']]];
$hosts[] = ['hostid' => '10102', 'host' => 'CLIENTE_DEMO_FORTIGATE', 'name' => 'CLIENTE_DEMO_FORTIGATE', 'status' => '0', 'maintenance_status' => '0', 'groupid' => '10', 'interfaces' => [['type' => '2', 'ip' => '10.10.0.2', 'dns' => '', 'available' => '1', 'error' => '']]];
$hosts[] = ['hostid' => '10103', 'host' => 'OUTRO_SW', 'name' => 'OUTRO_SW', 'status' => '0', 'maintenance_status' => '0', 'groupid' => '11', 'interfaces' => [['type' => '2', 'ip' => '10.20.0.1', 'dns' => '', 'available' => '1', 'error' => '']]];
$hostById = array_column($hosts, null, 'hostid');

$items = [
  ['itemid' => '20001', 'name' => 'CPU utilization', 'key_' => 'system.cpu.util', 'units' => '%', 'value_type' => '0', 'base' => 45, 'amp' => 30],
  ['itemid' => '20002', 'name' => 'Memory utilization', 'key_' => 'vm.memory.utilization', 'units' => '%', 'value_type' => '0', 'base' => 70, 'amp' => 10],
  ['itemid' => '20003', 'name' => 'Space utilization /', 'key_' => 'vfs.fs.size[/,pused]', 'units' => '%', 'value_type' => '0', 'base' => 88, 'amp' => 3],
  ['itemid' => '20004', 'name' => 'Interface eth0: Bits received', 'key_' => 'net.if.in[eth0]', 'units' => 'bps', 'value_type' => '3', 'base' => 6.5e8, 'amp' => 3e8],
  ['itemid' => '20005', 'name' => 'Interface eth0: Bits sent', 'key_' => 'net.if.out[eth0]', 'units' => 'bps', 'value_type' => '3', 'base' => 1.8e8, 'amp' => 1e8],
  ['itemid' => '20006', 'name' => 'System uptime', 'key_' => 'system.uptime', 'units' => 'uptime', 'value_type' => '3', 'base' => 1234567, 'amp' => 0],
];
foreach ($items as &$it) $it['hostid'] = '10001';
unset($it);
$lab = [
  // NetFlow link
  ['10101', 'NetFlow - Velocidade IN', 'bps', 6.2e7, 2e7], ['10101', 'NetFlow - Velocidade OUT', 'bps', 2.1e7, 1e7],
  ['10101', 'NetFlow - Volume IN', 'B', 3.4e10, 1e8], ['10101', 'NetFlow - Volume OUT', 'B', 9.1e9, 5e7],
  ['10101', 'NetFlow - Velocidade Contratada', 'bps', 1e8, 0],
  // FortiGate (template "Fortigate Master API")
  ['10102', 'Interface port1 (WAN1 - Operadora A): Tráfego IN', 'bps', 3.2e8, 1.2e8], ['10102', 'Interface port1 (WAN1 - Operadora A): Tráfego OUT', 'bps', 9e7, 4e7],
  ['10102', 'Interface port1 (WAN1 - Operadora A): Link Status', '', 1, 0],
  ['10102', 'Interface port2 (WAN2 - Operadora B): Tráfego IN', 'bps', 4.5e7, 2e7], ['10102', 'Interface port2 (WAN2 - Operadora B): Tráfego OUT', 'bps', 1.2e7, 6e6],
  ['10102', 'Interface port2 (WAN2 - Operadora B): Link Status', '', 1, 0],
  ['10102', 'Interface port3 (LAN): Tráfego IN', 'bps', 0, 0], ['10102', 'Interface port3 (LAN): Tráfego OUT', 'bps', 0, 0], ['10102', 'Interface port3 (LAN): Link Status', '', 0, 0],
  ['10102', 'VPN IPsec: VPN-MATRIZ - Tráfego IN', 'bps', 2.2e7, 1e7], ['10102', 'VPN IPsec: VPN-MATRIZ - Tráfego OUT', 'bps', 8e6, 4e6],
  ['10102', 'VPN IPsec: VPN-MATRIZ [200.10.20.30] - Status', '', 1, 0],
  ['10102', 'VPN IPsec: VPN-FILIAL-SUL - Tráfego IN', 'bps', 4e6, 2e6], ['10102', 'VPN IPsec: VPN-FILIAL-SUL - Tráfego OUT', 'bps', 1e6, 5e5],
  ['10102', 'VPN IPsec: VPN-FILIAL-SUL [0.0.0.0] - Status', '', 1, 0],
  ['10102', 'BGP Peer: 177.10.0.1 (AS 65001) - Status', '', 1, 0], ['10102', 'BGP Peer: 177.10.0.1 (AS 65001) - Prefixos Aceitos', '', 912345, 0],
  ['10102', 'VPN SSL: maria.souza (10.212.134.200) - Tráfego', 'B', 3.1e8, 0], ['10102', 'VPN SSL: maria.souza (10.212.134.200) - Status', '', 1, 0],
  ['10102', 'IPS: Backdoor.DoublePulsar (block) - Contagem', '', 1420, 300], ['10102', 'IPS: SSL.Anonymous.Ciphers.Negotiation (pass) - Contagem', '', 230, 80],
  ['10103', 'Interface Gi0/1: Bits received', 'bps', 1e8, 1e7],
];
foreach ($lab as $i => [$hostid, $name, $units, $base, $amp]) {
  $items[] = ['itemid' => (string) (21000 + $i), 'hostid' => $hostid, 'name' => $name, 'key_' => 'lab.item[' . $i . ']', 'units' => $units,
    'value_type' => str_contains($name, 'Status') || str_contains($name, 'Contagem') || str_contains($name, 'Prefixos') ? '3' : '0', 'base' => $base, 'amp' => $amp];
}
$val = function ($it, $t) {
  if (str_contains($it['name'], 'Volume') || str_contains($it['name'], 'VPN SSL') && str_contains($it['name'], 'Tráfego')) {
    return round($it['base'] + ($t % 86400) * 1200, 0); // growing counters
  }
  return max(0, round($it['base'] + sin($t / 600) * $it['amp'] * .6 + (crc32((string) $t . $it['itemid']) % 1000 / 1000 - .5) * $it['amp'], 2));
};
$ids = fn ($v) => array_map('strval', (array) $v);
$groupHosts = function (array $gids) use ($hosts) {
  return array_values(array_map(fn ($h) => $h['hostid'], array_filter($hosts, fn ($h) => in_array($h['groupid'], $gids, true))));
};

$triggers = [
  ['triggerid' => '30001', 'description' => 'Servidor 4 is unavailable by ICMP', 'priority' => '5', 'lastchange' => (string) (time() - 600), 'value' => '1', 'hostid' => '10004'],
  ['triggerid' => '30002', 'description' => 'High CPU utilization (over 90% for 5m)', 'priority' => '4', 'lastchange' => (string) (time() - 3000), 'value' => '1', 'hostid' => '10002'],
  ['triggerid' => '30003', 'description' => 'Disk space is low (used > 85%)', 'priority' => '2', 'lastchange' => (string) (time() - 90000), 'value' => '1', 'hostid' => '10001'],
  ['triggerid' => '30101', 'description' => 'Interface port3 (LAN): Link down', 'priority' => '4', 'lastchange' => (string) (time() - 1500), 'value' => '1', 'hostid' => '10102'],
  ['triggerid' => '30102', 'description' => 'IPS: Backdoor.DoublePulsar acima de 1000 eventos', 'priority' => '3', 'lastchange' => (string) (time() - 5400), 'value' => '1', 'hostid' => '10102'],
  ['triggerid' => '30103', 'description' => 'Uso do link acima de 80% da banda contratada', 'priority' => '2', 'lastchange' => (string) (time() - 200000), 'value' => '1', 'hostid' => '10101'],
  ['triggerid' => '30104', 'description' => 'Temperatura da CPU elevada', 'priority' => '1', 'lastchange' => (string) (time() - 40000), 'value' => '1', 'hostid' => '10102'],
  ['triggerid' => '30199', 'description' => 'Switch de outro cliente sem resposta', 'priority' => '5', 'lastchange' => (string) (time() - 700), 'value' => '1', 'hostid' => '10103'],
];
$hostRef = fn ($hid) => ['hostid' => $hid, 'name' => $hostById[$hid]['name'], 'host' => $hostById[$hid]['host'], 'maintenance_status' => $hostById[$hid]['maintenance_status']];
$scopeHosts = function ($p) use ($ids, $groupHosts) {
  $h = isset($p['hostids']) ? $ids($p['hostids']) : null;
  if (isset($p['groupids'])) { $g = $groupHosts($ids($p['groupids'])); $h = $h === null ? $g : array_values(array_intersect($h, $g)); }
  return $h; // null = all
};

switch ($m) {
  case 'hostgroup.get':
    $r = $groups;
    if (isset($p['groupids'])) $r = array_values(array_filter($r, fn ($g) => in_array($g['groupid'], $ids($p['groupids']), true)));
    $out($r);
  case 'host.get':
    $hs = $scopeHosts($p);
    $r = array_values(array_filter($hosts, fn ($h) => $hs === null || in_array($h['hostid'], $hs, true)));
    $out(array_slice(array_map(fn ($h) => array_diff_key($h, ['groupid' => 1]), $r), 0, (int) ($p['limit'] ?? 1000)));
  case 'item.get':
    $now = time(); $r = [];
    $hs = $scopeHosts($p);
    foreach ($items as $it) {
      if (!empty($p['itemids']) && !in_array($it['itemid'], $ids($p['itemids']), true)) continue;
      if ($hs !== null && !in_array($it['hostid'], $hs, true)) continue;
      if ($hs === null && empty($p['itemids']) && $it['hostid'] !== '10001') continue; // legacy behaviour
      if (isset($p['filter']['value_type']) && !in_array((int) $it['value_type'], array_map('intval', (array) $p['filter']['value_type']), true)) continue;
      $h = $hostById[$it['hostid']];
      $r[] = ['itemid' => $it['itemid'], 'name' => $it['name'], 'key_' => $it['key_'], 'units' => $it['units'], 'value_type' => $it['value_type'],
        'lastvalue' => (string) $val($it, $now), 'prevvalue' => (string) $val($it, $now - 60), 'lastclock' => (string) $now, 'hostid' => $it['hostid'], 'status' => '0', 'state' => '0', 'error' => '',
        'hosts' => [['hostid' => $h['hostid'], 'host' => $h['host'], 'name' => $h['name']]]];
    }
    $out($r);
  case 'history.get': case 'trend.get':
    $r = []; $step = $m === 'trend.get' ? 3600 : 60;
    foreach ($items as $it) {
      if (!in_array($it['itemid'], $ids($p['itemids'] ?? []), true)) continue;
      for ($t = (int) $p['time_from'] - ((int) $p['time_from'] % $step); $t <= ($p['time_till'] ?? time()); $t += $step) {
        $r[] = $m === 'trend.get' ? ['itemid' => $it['itemid'], 'clock' => (string) $t, 'value_avg' => (string) $val($it, $t), 'value_min' => '0', 'value_max' => '0']
          : ['itemid' => $it['itemid'], 'clock' => (string) $t, 'value' => (string) $val($it, $t)];
      }
    }
    $out($r);
  case 'trigger.get':
    $hs = $scopeHosts($p);
    $min = (int) ($p['min_severity'] ?? 0);
    $r = [];
    foreach ($triggers as $t) {
      if (!empty($p['triggerids']) && !in_array($t['triggerid'], $ids($p['triggerids']), true)) continue;
      if ($hs !== null && !in_array($t['hostid'], $hs, true)) continue;
      if ((int) $t['priority'] < $min) continue;
      $r[] = array_diff_key($t, ['hostid' => 1]) + ['comments' => '', 'url' => '', 'manual_close' => '0', 'hosts' => [$hostRef($t['hostid'])]];
    }
    $out($r);
  case 'problem.get': case 'event.get':
    $hs = $scopeHosts($p);
    $r = [];
    $events = [];
    foreach ($triggers as $i => $t) {
      $events[] = ['eventid' => (string) (90000 + $i), 'objectid' => $t['triggerid'], 'clock' => $t['lastchange'], 'name' => $t['description'], 'severity' => $t['priority'],
        'r_eventid' => '0', 'acknowledged' => $i % 3 === 0 ? '1' : '0', 'suppressed' => '0', 'opdata' => '', 'hostid' => $t['hostid'],
        'tags' => [['tag' => 'scope', 'value' => $i % 2 ? 'availability' : 'performance']]];
    }
    if ($m === 'event.get') { // a few resolved events in the last hours
      foreach ([2, 5, 9, 14, 20] as $k => $h) {
        $events[] = ['eventid' => (string) (95000 + $k), 'objectid' => '30101', 'clock' => (string) (time() - $h * 3600), 'name' => 'Interface port2 (WAN2): Link down', 'severity' => (string) (3 + $k % 3),
          'r_eventid' => (string) (96000 + $k), 'acknowledged' => '1', 'suppressed' => '0', 'opdata' => '', 'hostid' => '10102', 'tags' => []];
      }
    }
    foreach ($events as $e) {
      if ($hs !== null && !in_array($e['hostid'], $hs, true)) continue;
      if (isset($p['severities']) && !in_array((int) $e['severity'], array_map('intval', (array) $p['severities']), true)) continue;
      if (isset($p['time_from']) && (int) $e['clock'] < (int) $p['time_from']) continue;
      $row = array_diff_key($e, ['hostid' => 1]);
      $row['acknowledges'] = $e['acknowledged'] === '1' ? [['clock' => (string) (time() - 100), 'message' => 'Em análise', 'action' => '2']] : [];
      if ($m === 'event.get') { unset($row['acknowledges']); $row['hosts'] = [$hostRef($e['hostid'])]; }
      $r[] = $row;
    }
    $out($r);
}
$err("Method $m not mocked");
