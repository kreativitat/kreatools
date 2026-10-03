<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/** Shared, entity-isolated text intelligence service. No business data writes. */
class KreaToolsIntelligence
{
    private $db;

    public function __construct($db)
    {
        $this->db = $db;
    }

    /** Require an authenticated internal actor; CLI callers must load a real user. */
    private function authorize($admin = false)
    {
        global $conf, $user;
        if (empty($user->id) || !empty($user->socid) || empty($conf->entity)
            || !isModEnabled('kreatools')
            || ($admin ? empty($user->admin) : (empty($user->admin) && !$user->hasRight('kreatools', 'intelligence', 'use')))) {
            throw new RuntimeException('KreaToolsLLMAccessDenied');
        }
    }

    /** Read only the active entity: never inherit entity-zero credentials. */
    private function readConfig()
    {
        global $conf;
        $sql = 'SELECT '.$this->db->decrypt('value').' AS value FROM '.MAIN_DB_PREFIX.'const WHERE name = '.$this->db->encrypt('KREATOOLS_LLM_CONFIG').' AND entity = '.((int) $conf->entity);
        $res = $this->db->query($sql);
        if (!$res) {
            throw new RuntimeException('KreaToolsLLMConfigError');
        }
        $row = $this->db->fetch_object($res);
        $this->db->free($res);
        $config = $row ? json_decode($row->value, true) : array();
        if (!is_array($config)) {
            throw new RuntimeException('KreaToolsLLMConfigError');
        }
        return array_merge(array('enabled' => 0, 'provider' => 'openrouter', 'base_url' => 'https://openrouter.ai/api/v1',
            'model' => '', 'key' => '', 'allow_local' => 0, 'timeout' => 60, 'max_tokens' => 2048), $config);
    }

    /** Admin settings without exposing the stored credential. */
    public function getSettings()
    {
        $this->authorize(true);
        $config = $this->readConfig();
        $config['has_key'] = !empty($config['key']);
        unset($config['key']);
        return $config;
    }

    private function validateConfig(array $config)
    {
        if (!in_array($config['provider'], array('openrouter', 'ollama', 'compatible'), true)) {
            throw new RuntimeException('KreaToolsLLMInvalidConfig');
        }
        $url = parse_url($config['base_url']);
        if (!$url || empty($url['host']) || empty($url['scheme']) || isset($url['user']) || isset($url['pass'])
            || isset($url['query']) || isset($url['fragment']) || preg_match('/[\s\x00-\x1f\x7f]/', $config['base_url'])
            || !in_array($url['scheme'], array('https', 'http'), true)
            || ($url['scheme'] === 'http' && ($config['provider'] !== 'ollama' || empty($config['allow_local'])))
            || ($config['provider'] === 'openrouter' && $config['base_url'] !== 'https://openrouter.ai/api/v1')
            || substr($config['base_url'], -17) === '/chat/completions'
            || !is_string($config['model']) || strlen($config['model']) > 200 || preg_match('/[\s\x00-\x1f]/', $config['model'])
            || $config['timeout'] < 1 || $config['timeout'] > 300 || $config['max_tokens'] < 1 || $config['max_tokens'] > 32768
            || (!empty($config['enabled']) && ($config['model'] === '' || ($config['provider'] !== 'ollama' && empty($config['key']))))) {
            throw new RuntimeException('KreaToolsLLMInvalidConfig');
        }
    }

    /** Save one atomic native constant; blank key preserves it only for the same endpoint. */
    public function saveSettings(array $input, $apiKey = '', $clearKey = false)
    {
        global $conf;
        $this->authorize(true);
        require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
        require_once DOL_DOCUMENT_ROOT.'/core/lib/security.lib.php';
        $previous = $this->readConfig();
        $config = array();
        foreach (array('enabled', 'provider', 'base_url', 'model', 'allow_local', 'timeout', 'max_tokens') as $field) {
            if (!isset($input[$field]) || !is_scalar($input[$field])) {
                throw new RuntimeException('KreaToolsLLMInvalidConfig');
            }
            $config[$field] = $input[$field];
        }
        $config['base_url'] = rtrim(trim($config['base_url']), '/');
        $config['model'] = trim($config['model']);
        $config['key'] = (!$clearKey && $config['provider'] === $previous['provider'] && $config['base_url'] === $previous['base_url']) ? $previous['key'] : '';
        if ($apiKey !== '' && !$clearKey) {
            if (!is_string($apiKey) || preg_match('/[\s\x00-\x1f\x7f]/', $apiKey) || strlen($apiKey) > 4096 || strpos($apiKey, 'dolcrypt:') === 0
                || !function_exists('dolEncrypt')) {
                throw new RuntimeException('KreaToolsLLMKeyError');
            }
            $config['key'] = dolEncrypt($apiKey);
            if (strpos($config['key'], 'dolcrypt:') !== 0 || dolDecrypt($config['key']) !== $apiKey) {
                throw new RuntimeException('KreaToolsLLMKeyError');
            }
        }
        foreach (array('enabled', 'allow_local', 'timeout', 'max_tokens') as $field) {
            if (filter_var($config[$field], FILTER_VALIDATE_INT) === false) {
                throw new RuntimeException('KreaToolsLLMInvalidConfig');
            }
            $config[$field] = (int) $config[$field];
        }
        $this->validateConfig($config);
        $json = json_encode($config);
        if ($json === false || $this->db->begin() <= 0) {
            throw new RuntimeException('KreaToolsLLMConfigError');
        }
        if (dolibarr_set_const($this->db, 'KREATOOLS_LLM_CONFIG', $json, 'chaine', 0, '', (int) $conf->entity) <= 0 || $this->db->commit() <= 0) {
            $this->db->rollback();
            throw new RuntimeException('KreaToolsLLMConfigError');
        }
    }

    /**
     * Text chat. Options: model, max_tokens (within configured cap), temperature, json.
     * Returns ok/text/model/usage/finish_reason or ok=false/error/http_status.
     * Calling modules remain responsible for their business permissions and output validation.
     */
    public function chat(array $messages, array $options = array())
    {
        try {
            $this->authorize();
            $config = $this->readConfig();
            if (empty($config['enabled'])) {
                throw new RuntimeException('KreaToolsLLMDisabled');
            }
            $this->validateConfig($config);
            if (getDolGlobalInt('MAIN_CURL_DEBUG')) {
                throw new RuntimeException('KreaToolsLLMDebugUnsafe');
            }
            if (!$messages || count($messages) > 100 || array_diff(array_keys($options), array('model', 'max_tokens', 'temperature', 'json'))) {
                throw new RuntimeException('KreaToolsLLMInvalidRequest');
            }
            foreach ($messages as $message) {
                if (!is_array($message) || !isset($message['role'], $message['content'])
                    || array_diff(array_keys($message), array('role', 'content'))
                    || !in_array($message['role'], array('system', 'user', 'assistant'), true) || !is_string($message['content'])) {
                    throw new RuntimeException('KreaToolsLLMInvalidRequest');
                }
            }
            $model = isset($options['model']) ? $options['model'] : $config['model'];
            $tokens = isset($options['max_tokens']) ? $options['max_tokens'] : (int) $config['max_tokens'];
            if (!is_string($model) || $model === '' || strlen($model) > 200 || preg_match('/[\s\x00-\x1f]/', $model)
                || !is_int($tokens) || $tokens < 1 || $tokens > $config['max_tokens']) {
                throw new RuntimeException('KreaToolsLLMInvalidRequest');
            }
            $payload = array('model' => $model, 'messages' => array_values($messages), 'stream' => false, 'max_tokens' => $tokens);
            if (isset($options['temperature'])) {
                if (!is_numeric($options['temperature']) || $options['temperature'] < 0 || $options['temperature'] > 2) {
                    throw new RuntimeException('KreaToolsLLMInvalidRequest');
                }
                $payload['temperature'] = (float) $options['temperature'];
            }
            if (!empty($options['json'])) {
                $payload['response_format'] = array('type' => 'json_object');
            }
            $body = json_encode($payload);
            if ($body === false || strlen($body) > 1048576) {
                throw new RuntimeException('KreaToolsLLMInvalidRequest');
            }
            require_once DOL_DOCUMENT_ROOT.'/core/lib/security.lib.php';
            $headers = array('Content-Type: application/json', 'Accept: application/json');
            if ($config['key'] !== '') {
                if (!function_exists('dolDecrypt') || strpos($config['key'], 'dolcrypt:') !== 0) {
                    throw new RuntimeException('KreaToolsLLMKeyError');
                }
                $key = dolDecrypt($config['key']);
                if (!$key || $key === $config['key'] || preg_match('/[\s\x00-\x1f\x7f]/', $key)) {
                    throw new RuntimeException('KreaToolsLLMKeyError');
                }
                $headers[] = 'Authorization: Bearer '.$key;
            }
            $response = $this->request($config, $body, $headers);
            $status = isset($response['http_code']) ? (int) $response['http_code'] : 0;
            if (!empty($response['curl_error_no']) || $status !== 200) {
                return $this->failure('KreaToolsLLMProviderError', $status);
            }
            $data = json_decode($response['content'], true);
            $choice = isset($data['choices'][0]) ? $data['choices'][0] : array();
            if (!empty($data['error']) || !isset($choice['message']['content']) || !is_string($choice['message']['content'])
                || trim($choice['message']['content']) === '' || !isset($choice['finish_reason']) || $choice['finish_reason'] !== 'stop') {
                return $this->failure('KreaToolsLLMIncompleteResponse', $status);
            }
            if (!empty($options['json'])) {
                json_decode($choice['message']['content']);
                if (json_last_error() !== JSON_ERROR_NONE || substr(ltrim($choice['message']['content']), 0, 1) !== '{') {
                    return $this->failure('KreaToolsLLMInvalidJSON', $status);
                }
            }
            return array('ok' => true, 'text' => $choice['message']['content'], 'model' => isset($data['model']) ? $data['model'] : $model,
                'usage' => isset($data['usage']) && is_array($data['usage']) ? $data['usage'] : array(), 'finish_reason' => $choice['finish_reason']);
        } catch (RuntimeException $e) {
            return $this->failure(preg_match('/^KreaToolsLLM[A-Za-z]+$/', $e->getMessage()) ? $e->getMessage() : 'KreaToolsLLMConfigError');
        }
    }

    /** Native HTTP helper retains proxy/SSRF policy; redirects and debug disclosure are disabled. */
    protected function request(array $config, $body, array $headers)
    {
        require_once DOL_DOCUMENT_ROOT.'/core/lib/geturl.lib.php';
        if (!function_exists('curl_init') || (new ReflectionFunction('getURLContent'))->getNumberOfParameters() < 11) {
            throw new RuntimeException('KreaToolsLLMTransportUnavailable');
        }
        $content = '';
        $curlOptions = array(CURLINFO_HEADER_OUT => false, CURLOPT_VERBOSE => false, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_HEADER => false,
            CURLOPT_WRITEFUNCTION => function ($handle, $chunk) use (&$content) {
                if (strlen($content) + strlen($chunk) > 4194304) {
                    return 0;
                }
                $content .= $chunk;
                return strlen($chunk);
            });
        $response = getURLContent($config['base_url'].'/chat/completions', 'POSTALREADYFORMATED', $body, 0, $headers,
            array('http', 'https'), empty($config['allow_local']) ? 0 : 2, 1, 10, (int) $config['timeout'], $curlOptions);
        $response['content'] = $content;
        return $response;
    }

    private function failure($code, $status = 0)
    {
        // Never log prompts, provider response bodies or credentials.
        dol_syslog('KreaToolsIntelligence '.$code.' HTTP '.((int) $status), LOG_WARNING);
        return array('ok' => false, 'error' => $code, 'http_status' => (int) $status);
    }
}
