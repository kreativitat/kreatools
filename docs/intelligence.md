# KreaTools shared intelligence

KreaTools 1.8.0 provides one centrally managed provider configuration per active Dolibarr entity. Supported protocol: non-streaming text Chat Completions, including optional JSON-object output. OpenRouter, Ollama and other OpenAI-compatible providers use the same module API. Providers with different native protocols require an adapter and are not implicitly supported.

## Setup

1. Install the changed files alongside KreaTools 1.7.0 and refresh KreaTools module activation to register the new permission. No SQL migration is required. Do not deploy this worktree wholesale over installation-specific changes.
2. Open KreaTools setup → Intelligence as an internal administrator.
3. Choose the provider, its API base URL, exact model ID, timeout and output token cap. OpenRouter uses `https://openrouter.ai/api/v1`. Ollama typically uses `http://localhost:11434/v1`; choose the address reachable from the Dolibarr container and explicitly allow local endpoints. Other compatible providers require HTTPS. KreaTools does not install an Ollama server.
4. Enter the API key (optional for Ollama), enable the service and save. Keys are encrypted using Dolibarr's instance encryption key. Preserve that key with private instance backups. Blank retains the previous key only for the same provider and URL. Changing either clears it unless replaced.
5. Grant **Use the shared KreaTools intelligence service** to appropriate internal users or service accounts. Calling modules must also enforce their own business/data permissions.
6. Test saved configuration. This sends a small real request and may incur provider charges. It does not save unsaved form edits.

The feature requires native `dolEncrypt`/`dolDecrypt` when storing credentials and an 11-argument `getURLContent` implementation. Checks use the local Dolibarr source tree; legacy versions in the module descriptor are not a claim of intelligence feature compatibility. No real provider credentials have been configured or tested in this implementation session.

## Call from another module

```php
dol_include_once('/kreatools/class/kreatoolsintelligence.class.php');
$intelligence = new KreaToolsIntelligence($db);
$result = $intelligence->chat(array(
    array('role' => 'system', 'content' => 'Summarize the supplied text accurately.'),
    array('role' => 'user', 'content' => $authorizedText)
), array('max_tokens' => 512));

if (!$result['ok']) {
    // Translation keys are in kreatools@kreatools. Never retry writes automatically.
    $langs->load('kreatools@kreatools');
    setEventMessages($langs->trans($result['error']), null, 'errors');
} else {
    print dol_escape_htmltag($result['text']);
}
```

Modules that require this service should declare `modKreaTools` in their native module dependencies. Optional integrations should check `isModEnabled('kreatools')` first. Cron/CLI callers must bootstrap Dolibarr, load a real authorized internal `$user`, and establish the intended `$conf->entity`. There is no anonymous/system bypass.

Options: `model` overrides the default model; `max_tokens` must be an integer within the administrator cap; `temperature` is optional in [0, 2]; `json => true` requests a JSON object and rejects invalid JSON. Include explicit JSON instructions in the messages. Model capabilities vary; unsupported options return a sanitized failure. Endpoints, keys and entity cannot be overridden by a call. Do not pass arbitrary request options from users.

Success: `ok`, `text`, `model`, `usage` (provider-reported, possibly empty), `finish_reason`. Failure: `ok=false`, translation-key `error`, `http_status` (zero if unavailable). Truncation, refusal, tool-call-only and malformed responses fail closed. No partial text is returned as success. JSON validity does not prove semantic or schema correctness; callers must validate fields and business rules.

Limits: 100 text messages, 1 MiB serialized request, 4 MiB response, configured timeout of 1–300 seconds, output cap of 1–32768 tokens. No streaming, image input, embeddings, tool execution, conversation persistence, per-module profiles, automatic retries or provider fallback in this release. Prompts and completions are not persisted by KreaTools. Provider retention policies still apply. Never treat output as permission to write accounting or other ERP records.

## Verification

```sh
DOLIBARR_DOCUMENT_ROOT=/path/to/dolibarr/htdocs php test/intelligence_test.php
php test/monthly_settlement_test.php
```

The intelligence suite uses native encryption/constant functions with a fake database and real native HTTP against disposable loopback fixtures (pcntl required for transport tests). It checks entity isolation, permissions, key replacement, limits, provider errors, JSON/truncation, transaction failure, redirects, response caps and credential-free logs. Database integration, authenticated setup-page rendering/CSRF behavior, real provider acceptance and live deployment require environment verification before production rollout.

Protocol references: [OpenRouter](https://openrouter.ai/docs/quickstart), [Ollama](https://github.com/ollama/ollama/blob/main/docs/api/openai-compatibility.mdx).
