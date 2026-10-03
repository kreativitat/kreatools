<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}
// DOLIBARR_DOCUMENT_ROOT must point to a local Dolibarr source tree (no database needed).
define('DOL_DOCUMENT_ROOT', getenv('DOLIBARR_DOCUMENT_ROOT'));
define('MAIN_DB_PREFIX', 'test_');
require_once __DIR__.'/../class/kreatoolsintelligence.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/security.lib.php';
$logs = array();
function dol_syslog($message, $level = 7, ...$args) { global $logs; $logs[] = $message; }
function getDolGlobalInt($name, $default = 0) { global $conf; return isset($conf->global->$name) ? (int) $conf->global->$name : $default; }
function getDolGlobalString($name, $default = '') { global $conf; return isset($conf->global->$name) ? (string) $conf->global->$name : $default; }
function isModEnabled($name) { global $enabled; return $enabled; }
function ascii_check($value) { return is_string($value) && !preg_match('/[^\x20-\x7e]/', $value); }
class IntelligenceActor {
    public $id = 1, $admin = 1, $socid = 0, $allow = true;
    public function hasRight(...$args) { return $this->allow; }
}
class IntelligenceDb {
    public $rows = array(), $queries = array(), $fail = false, $failWrite = false, $rollback = false;
    private $snapshot;
    public function encrypt($s) { return "'".addslashes($s)."'"; }
    public function decrypt($s) { return $s; }
    public function escape($s) { return addslashes($s); }
    public function query($sql) {
        $this->queries[] = $sql;
        if ($this->fail) { return false; }
        if (strpos($sql, 'SELECT') === 0) {
            preg_match('/entity = (\d+)/', $sql, $m);
            return (object) array('value' => isset($this->rows[$m[1]]) ? $this->rows[$m[1]] : null);
        }
        if ($this->failWrite) { return false; }
        if (strpos($sql, 'DELETE') === 0) {
            preg_match('/entity = (\d+)/', $sql, $m); unset($this->rows[$m[1]]);
        } elseif (strpos($sql, 'INSERT') === 0) {
            preg_match("/VALUES \\('[^']+', '((?:\\\\.|[^'])*)', 'chaine', 0, '', (\\d+)\\)/s", $sql, $m);
            if (!$m) { throw new Exception('Unparsed SQL'); }
            $this->rows[$m[2]] = stripslashes($m[1]);
        }
        return true;
    }
    public function fetch_object($r) { return $r->value === null ? false : $r; }
    public function free($r) {}
    public function begin() { if ($this->snapshot === null) { $this->snapshot = $this->rows; } return 1; }
    public function commit() { return 1; }
    public function rollback() { $this->rows = $this->snapshot; $this->rollback = true; return 1; }
}
class IntelligenceMock extends KreaToolsIntelligence {
    public $calls = 0, $payload, $headers;
    public $reply = array('http_code' => 200, 'content' => '{"model":"test-model","choices":[{"message":{"content":"OK"},"finish_reason":"stop"}],"usage":{"total_tokens":4}}');
    protected function request(array $config, $body, array $headers) { $this->calls++; $this->payload = json_decode($body, true); $this->headers = $headers; return $this->reply; }
}
class IntelligenceHooks { public function executeHooks(...$args) { return 0; } }
$hookmanager = new IntelligenceHooks();
$conf = (object) array('entity' => 7, 'global' => new stdClass(), 'file' => (object) array('instance_unique_id' => 'test-only-instance-key'));
$user = new IntelligenceActor(); $enabled = true; $db = new IntelligenceDb();
$config = array('enabled' => 1, 'provider' => 'openrouter', 'base_url' => 'https://openrouter.ai/api/v1', 'model' => 'test-model', 'allow_local' => 0, 'timeout' => 30, 'max_tokens' => 128);
$service = new IntelligenceMock($db);
$n = 0;
function check($condition, $label) { global $n; $n++; if (!$condition) { throw new Exception('FAIL '.$label); } }
function rejects($callback, $code) { try { $callback(); } catch (RuntimeException $e) { return $e->getMessage() === $code; } return false; }
$service->saveSettings($config, 'test-secret');
check(strpos($db->rows[7], 'test-secret') === false, 'key encrypted');
check(!isset($service->getSettings()['key']) && $service->getSettings()['has_key'], 'key never returned');
$msg = array(array('role' => 'user', 'content' => 'private-prompt'));
check($service->chat($msg)['text'] === 'OK', 'success');
check(in_array('Authorization: Bearer test-secret', $service->headers), 'decrypted only for transport');
check($service->payload['max_tokens'] === 128 && $service->payload['stream'] === false, 'bounded nonstream request');
$service->saveSettings($config);
check($service->chat($msg)['ok'], 'blank key preserves credential');
$other = $config; $other['provider'] = 'compatible'; $other['base_url'] = 'https://example.com/v1';
check(rejects(function () use ($service, $other) { $service->saveSettings($other); }, 'KreaToolsLLMInvalidConfig'), 'endpoint change cannot reuse key');
$conf->entity = 8;
check($service->chat($msg)['error'] === 'KreaToolsLLMDisabled', 'no cross-entity fallback');
$conf->entity = 7;
$user->admin = 0; $user->allow = false;
check($service->chat($msg)['error'] === 'KreaToolsLLMAccessDenied', 'permission denied');
$user->allow = true;
check($service->chat($msg)['ok'], 'authorized nonadmin');
check(rejects(function () use ($service) { $service->getSettings(); }, 'KreaToolsLLMAccessDenied'), 'nonadmin settings denied');
$user->admin = 1; $user->socid = 1;
check($service->chat($msg)['error'] === 'KreaToolsLLMAccessDenied', 'external admin denied');
$user->socid = 0; $enabled = false;
check($service->chat($msg)['error'] === 'KreaToolsLLMAccessDenied', 'disabled module'); $enabled = true;
$conf->global->MAIN_CURL_DEBUG = 1;
check($service->chat($msg)['error'] === 'KreaToolsLLMDebugUnsafe', 'debug disclosure blocked'); $conf->global->MAIN_CURL_DEBUG = 0;
check($service->chat($msg, array('max_tokens' => 129))['error'] === 'KreaToolsLLMInvalidRequest', 'token cap');
check($service->chat($msg, array('base_url' => 'https://evil.invalid'))['error'] === 'KreaToolsLLMInvalidRequest', 'caller endpoint override blocked');
check($service->chat(array(array('role' => 'tool', 'content' => 'x')))['error'] === 'KreaToolsLLMInvalidRequest', 'unsupported role');
$service->reply = array('http_code' => 429, 'content' => 'private-prompt test-secret'); $before = $service->calls;
check($service->chat($msg)['http_status'] === 429 && $service->calls === $before + 1, 'rate limit no retry');
$service->reply = array('http_code' => 200, 'content' => '{broken');
check($service->chat($msg)['error'] === 'KreaToolsLLMIncompleteResponse', 'malformed response');
$service->reply['content'] = '{"choices":[{"message":{"content":"partial"},"finish_reason":"length"}]}';
check($service->chat($msg)['error'] === 'KreaToolsLLMIncompleteResponse', 'truncation is not success');
$service->reply['content'] = '{"choices":[{"message":{"content":"OK"},"finish_reason":"stop"}]}';
check($service->chat($msg, array('json' => true))['error'] === 'KreaToolsLLMInvalidJSON', 'JSON validated');
$service->reply['content'] = '{"choices":[{"message":{"content":"{\\"ok\\":true}"},"finish_reason":"stop"}]}';
check($service->chat($msg, array('json' => true))['ok'], 'JSON success');
$ollama = $config; $ollama['provider'] = 'ollama'; $ollama['base_url'] = 'http://localhost:11434/v1'; $ollama['allow_local'] = 1;
$service->saveSettings($ollama, '', true);
check(!$service->getSettings()['has_key'], 'Ollama optional key');
$ollama['allow_local'] = 0;
check(rejects(function () use ($service, $ollama) { $service->saveSettings($ollama); }, 'KreaToolsLLMInvalidConfig'), 'HTTP requires explicit local access');
$db->fail = true; check($service->chat($msg)['error'] === 'KreaToolsLLMConfigError', 'database fails closed'); $db->fail = false;
check(strpos(implode('', $logs), 'test-secret') === false && strpos(implode('', $logs), 'private-prompt') === false, 'safe logs');
$db->failWrite = true;
check(rejects(function () use ($service, $config) { $service->saveSettings($config, 'test-secret'); }, 'KreaToolsLLMConfigError') && $db->rollback, 'failed save rolls back');
echo "PASS $n intelligence checks\n";

// Exercise real Dolibarr getURLContent and PHP cURL against a disposable local socket.
if (!function_exists('pcntl_fork')) {
    fwrite(STDERR, "SKIP native transport checks: pcntl is unavailable\n");
    exit(0);
}
$db->failWrite = false;
foreach (array('success', 'redirect', 'oversized') as $scenario) {
    $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
    if (!$server) { throw new Exception('Cannot create fixture socket'); }
    $address = stream_socket_get_name($server, false);
    $pid = pcntl_fork();
    if ($pid === 0) {
        $socket = stream_socket_accept($server, 10);
        if (!$socket) { exit(2); }
        $request = '';
        while (strpos($request, "\r\n\r\n") === false) { $request .= fread($socket, 1024); }
        preg_match('/Content-Length: (\d+)/i', $request, $match);
        $offset = strpos($request, "\r\n\r\n") + 4;
        while (strlen($request) - $offset < (int) $match[1]) { $request .= fread($socket, 8192); }
        $body = json_decode(substr($request, $offset), true);
        if (strpos($request, 'POST /v1/chat/completions ') !== 0 || strpos($request, 'Authorization: Bearer transport-secret') === false || $body['messages'][0]['content'] !== 'private-prompt') { exit(3); }
        $response = $scenario === 'oversized' ? str_repeat('a', 4194305) : '{"choices":[{"message":{"content":"OK"},"finish_reason":"stop"}]}';
        $status = $scenario === 'redirect' ? "302 Found\r\nLocation: http://127.0.0.1:1/do-not-follow" : '200 OK';
        $output = "HTTP/1.1 $status\r\nContent-Type: application/json\r\nContent-Length: ".strlen($response)."\r\nConnection: close\r\n\r\n".$response;
        while ($output !== '') { $written = @fwrite($socket, $output); if (!$written) { break; } $output = substr($output, $written); }
        fclose($socket); fclose($server); exit(0);
    }
    fclose($server);
    $ollama['base_url'] = 'http://'.$address.'/v1'; $ollama['allow_local'] = 1;
    $service->saveSettings($ollama, 'transport-secret');
    $native = new KreaToolsIntelligence($db);
    $result = $native->chat($msg);
    pcntl_waitpid($pid, $status);
    check(pcntl_wexitstatus($status) === 0, 'fixture received expected request');
    check($scenario === 'success' ? $result['ok'] : !$result['ok'], 'native '.$scenario);
    if ($scenario === 'redirect') { check($result['http_status'] === 302, 'redirect never followed'); }
}
check(strpos(implode('', $logs), 'transport-secret') === false && strpos(implode('', $logs), 'private-prompt') === false, 'native helper logs exclude authorization and content');
echo "PASS $n total intelligence checks including native HTTP transport\n";
