<?php
require_once __DIR__ . '/chat_summary.inc.php';
# inc/azure-api.inc.php 
# AZURE API

if (!defined('STREAM_STOP_SENTINEL')) {
    define('STREAM_STOP_SENTINEL', '<<END_OF_REPLY>>');
}

if (!function_exists('smiles_debug_log')) {
    function smiles_debug_log($message) {
        $logFile = __DIR__ . '/../logs/smiles_debug.log';
        $line = date('c') . ' ' . $message . "\n";
        @file_put_contents($logFile, $line, FILE_APPEND);
    }
}

/**
 * Retrieves the GPT response by orchestrating the API call and processing the response.
 *
 * @param string $message The current user message.
 * @param int $chat_id The chat identifier.
 * @param string $user The user identifier.
 * @param string $deployment The deployment identifier.
 * @return array The processed API response.
 */
function azure_debug_log($label, $payload) {
    // No-op placeholder retained for compatibility. Previously wrote to assistant_msgs.log.
}

function using_mock_completion_backend(): bool {
    $flag = getenv('PLAYWRIGHT_FAKE_COMPLETIONS');
    if ($flag === false || $flag === '') {
        $flag = getenv('FAKE_CHAT_COMPLETIONS');
    }
    if ($flag === false || $flag === null) {
        return false;
    }

    $flag = strtolower(trim((string)$flag));
    return in_array($flag, ['1', 'true', 'yes', 'on'], true);
}

function trim_trailing_ellipsis(string $text): string {
    $original = $text;
    $text = rtrim($text);

    if ($text === '') {
        return $text;
    }

    $modified = false;
    $ellipsis = "\xE2\x80\xA6";
    if (mb_substr($text, -1, 1, 'UTF-8') === $ellipsis) {
        $text = rtrim(mb_substr($text, 0, mb_strlen($text, 'UTF-8') - 1, 'UTF-8'));
        $modified = true;
    }

    while (substr($text, -3) === '...') {
        $text = rtrim(substr($text, 0, -3));
        $modified = true;
    }

    if ($modified) {
        $lastChar = mb_substr($text, -1, 1, 'UTF-8');
        if ($lastChar !== '.' && $lastChar !== '!' && $lastChar !== '?') {
            $text .= '.';
        }
    }

    return $text;
}

function strip_stream_stop_sentinel(string $text): string {
    $sentinel = STREAM_STOP_SENTINEL;
    if ($sentinel === '') {
        return $text;
    }

    $variants = [
        $sentinel,
        $sentinel . "\n",
        $sentinel . "\r\n",
        "\n" . $sentinel,
        "\r\n" . $sentinel,
        "\n" . $sentinel . "\n",
        "\r\n" . $sentinel . "\r\n",
    ];

    foreach ($variants as $suffix) {
        if ($suffix === '') {
            continue;
        }
        if (str_ends_with($text, $suffix)) {
            $text = substr($text, 0, -strlen($suffix));
            $text = rtrim($text, "\r\n");
            break;
        }
    }

    return $text;
}

function consume_prompt_documents_for_client(): array {
    if (!isset($GLOBALS['last_prompt_documents_details'])) {
        return [];
    }
    $details = $GLOBALS['last_prompt_documents_details'];
    unset($GLOBALS['last_prompt_documents_details']);
    if (!is_array($details)) {
        return [];
    }
    return array_values($details);
}

function export_rag_citations_for_client(): array {
    $citations = $_SESSION['last_rag_citations'] ?? [];
    if (!is_array($citations)) {
        return [];
    }
    return array_values(array_filter($citations, static function ($entry) {
        return is_array($entry);
    }));
}

function persist_rag_usage_log(int $exchangeId, string $chatId, string $userId): void {
    global $pdo;

    if (!$pdo instanceof PDO) {
        return;
    }

    $citations = export_rag_citations_for_client();
    if (empty($citations)) {
        return;
    }

    $meta = $_SESSION['last_rag_meta'] ?? [];
    $model = $meta['embedding_model'] ?? null;
    $topK = isset($meta['top_k']) ? (int)$meta['top_k'] : null;
    $latency = isset($meta['latency_ms']) ? (int)$meta['latency_ms'] : null;

    try {
        $stmt = $pdo->prepare('DELETE FROM rag_usage_log WHERE exchange_id = :eid');
        $stmt->execute(['eid' => $exchangeId]);

        $insert = $pdo->prepare('
            INSERT INTO rag_usage_log (exchange_id, chat_id, user, query_embedding_model, top_k, latency_ms, citations)
            VALUES (:exchange_id, :chat_id, :user, :model, :top_k, :latency, :citations)
        ');
        $insert->execute([
            'exchange_id' => $exchangeId,
            'chat_id'     => $chatId,
            'user'        => $userId,
            'model'       => $model,
            'top_k'       => $topK,
            'latency'     => $latency,
            'citations'   => json_encode($citations, JSON_UNESCAPED_UNICODE),
        ]);
    } catch (Throwable $e) {
        error_log('persist_rag_usage_log error: ' . $e->getMessage());
    }
}

function fetch_rag_citations(int $exchangeId): array {
    global $pdo;
    if (!$pdo instanceof PDO || $exchangeId <= 0) {
        return [];
    }

    try {
        $stmt = $pdo->prepare('SELECT citations FROM rag_usage_log WHERE exchange_id = :eid LIMIT 1');
        $stmt->execute(['eid' => $exchangeId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row || empty($row['citations'])) {
            return [];
        }

        $decoded = json_decode($row['citations'], true);
        if (!is_array($decoded)) {
            return [];
        }

        return array_values(array_filter($decoded, static function ($entry) {
            return is_array($entry);
        }));
    } catch (Throwable $e) {
        error_log('fetch_rag_citations error: ' . $e->getMessage());
        return [];
    }
}

function stream_emit_event(?array &$streamOptions, string $type, array $payload = []): void {
    if (!is_array($streamOptions)) {
        return;
    }

    if (isset($streamOptions['state']) && is_array($streamOptions['state'])) {
        if (!isset($streamOptions['state']['last_event_at'])) {
            $streamOptions['state']['last_event_at'] = microtime(true);
        } else {
            $streamOptions['state']['last_event_at'] = microtime(true);
        }

        switch ($type) {
            case 'token':
                if (isset($payload['accumulated']) && is_string($payload['accumulated'])) {
                    $streamOptions['state']['accumulated'] = $payload['accumulated'];
                } else {
                    $text = isset($payload['text']) ? (string)$payload['text'] : '';
                    if ($text !== '') {
                        if (!isset($streamOptions['state']['accumulated'])) {
                            $streamOptions['state']['accumulated'] = $text;
                        } else {
                            $streamOptions['state']['accumulated'] .= $text;
                        }
                    }
                }
                break;
            case 'tool_call':
                if (!isset($streamOptions['state']['tool_calls']) || !is_array($streamOptions['state']['tool_calls'])) {
                    $streamOptions['state']['tool_calls'] = [];
                }
                $streamOptions['state']['tool_calls'][] = $payload;
                break;
            case 'finish':
                if (isset($payload['finish_reason'])) {
                    $streamOptions['state']['finish_reason'] = $payload['finish_reason'];
                }
                break;
            case 'heartbeat':
                // nothing to accumulate, state timestamp already updated
                break;
            case 'aborted':
                $streamOptions['state']['aborted'] = true;
                break;
            default:
                // no-op
                break;
        }
    }

    if (isset($streamOptions['on_event']) && is_callable($streamOptions['on_event'])) {
        try {
            $streamOptions['on_event']($type, $payload);
        } catch (Throwable $e) {
            error_log('stream handler error: ' . $e->getMessage());
        }
    }
}

/**
 * Returns a document snippet that fits within the provided token budget.
 *
 * @param string   $content          The document body.
 * @param int      $tokenBudget      Maximum tokens allowed for the snippet.
 * @param int|null $knownTokenLength Optional precomputed token length for the full content.
 *
 * @return array{text:string,tokens:int,truncated:bool}
 */
function truncate_document_for_budget(string $content, int $tokenBudget, ?int $knownTokenLength = null): array {
    $tokenBudget = max(0, (int)$tokenBudget);
    $totalTokens = $knownTokenLength ?? estimate_tokens($content);

    if ($tokenBudget <= 0) {
        return ['text' => '', 'tokens' => 0, 'truncated' => $totalTokens > 0];
    }
    if ($totalTokens <= $tokenBudget) {
        return ['text' => $content, 'tokens' => $totalTokens, 'truncated' => false];
    }

    $length = mb_strlen($content, 'UTF-8');
    if ($length === 0) {
        return ['text' => '', 'tokens' => 0, 'truncated' => false];
    }

    $low = 0;
    $high = $length;
    $best = '';
    $bestTokens = 0;

    while ($low <= $high) {
        $mid = (int)floor(($low + $high) / 2);
        if ($mid <= 0) {
            $candidate = '';
            $tokens = 0;
        } else {
            $candidate = mb_substr($content, 0, $mid, 'UTF-8');
            $tokens = estimate_tokens($candidate);
        }

        if ($tokens <= $tokenBudget) {
            $best = $candidate;
            $bestTokens = $tokens;
            $low = $mid + 1;
        } else {
            $high = $mid - 1;
        }
    }

    if ($best === '') {
        $best = mb_substr($content, 0, min(160, $length), 'UTF-8');
        $bestTokens = estimate_tokens($best);
    }

    $best = rtrim($best);
    $note = "\n\n[Content truncated to fit available context.]";
    $noteTokens = estimate_tokens($note);
    if ($best !== '' && ($bestTokens + $noteTokens) <= $tokenBudget) {
        $best .= $note;
        $bestTokens += $noteTokens;
    }

    return [
        'text'      => $best,
        'tokens'    => min($bestTokens, $tokenBudget),
        'truncated' => true,
    ];
}

function estimate_messages_tokens(array $messages): int {
    $total = 0;
    foreach ($messages as $msg) {
        if (!is_array($msg) || !isset($msg['content'])) {
            continue;
        }
        $content = $msg['content'];
        if (is_string($content)) {
            $total += estimate_tokens($content);
            continue;
        }
        if (is_array($content)) {
            foreach ($content as $part) {
                if (is_array($part) && isset($part['text'])) {
                    $total += estimate_tokens((string)$part['text']);
                } elseif (is_string($part)) {
                    $total += estimate_tokens($part);
                }
            }
        }
    }
    return $total;
}

/**
 * Build an excerpt for an oversized paste by combining leading context and,
 * where helpful, a trailing snippet.
 *
 * @param string      $content      Original user submission.
 * @param int         $tokenBudget  Maximum approximate tokens permitted for the excerpt.
 * @param int|null    $tokenCount   Optional pre-computed token length for the submission.
 *
 * @return string Excerpt suitable for inline prompts.
 */
function build_oversize_excerpt(string $content, int $tokenBudget, ?int $tokenCount = null): string {
    $tokenBudget = max(200, (int)$tokenBudget);
    $tokenCount  = $tokenCount ?? estimate_tokens($content);

    $headBudget = (int)max(120, floor($tokenBudget * 0.65));
    $tailBudget = max(0, $tokenBudget - $headBudget);

    $head = truncate_document_for_budget($content, $headBudget, ($tokenCount <= $headBudget) ? $tokenCount : null);
    $excerpt = rtrim($head['text']);

    if ($tokenCount > $tokenBudget && $tailBudget > 0) {
        $charBudget = max(240, (int)round($tailBudget * 3));
        $length = mb_strlen($content, 'UTF-8');
        if ($length > 0) {
            $tail = mb_substr($content, max(0, $length - $charBudget), null, 'UTF-8');
            $tail = trim($tail);
            if ($tail !== '') {
                $excerpt = rtrim($excerpt)
                    . "\n\n[...excerpt continues from end of submission...]\n\n"
                    . $tail;
            }
        }
    }

    return $excerpt;
}

/**
 * Promote an oversized pasted prompt into a queued document for RAG processing.
 *
 * @param string $message       Original user submission.
 * @param string $chat_id       Chat identifier.
 * @param string $user          Authenticated user.
 * @param array  $active_config Active deployment configuration.
 *
 * @return array{
 *   was_promoted:bool,
 *   original_prompt?:string,
 *   model_prompt?:string,
 *   placeholder_prompt?:string,
 *   document_id?:int,
 *   document_name?:string,
 *   excerpt?:string
 * }
 */
function maybe_promote_oversize_prompt(string $message, string $chat_id, string $user, array $active_config): array {
    global $config, $config_file, $pdo;

    $result = ['was_promoted' => false];

    $trimmed = trim($message);
    if ($trimmed === '' || empty($chat_id) || empty($user)) {
        return $result;
    }

    $contextLimit = (int)($active_config['context_limit'] ?? 0);
    if ($contextLimit <= 0) {
        return $result;
    }

    $reserve = isset($config['app']['oversize_min_reserve_tokens'])
        ? (int)$config['app']['oversize_min_reserve_tokens']
        : 8192;
    $reserve = max(1024, $reserve);

    $approxTokens = estimate_tokens($message);
    if ($approxTokens + $reserve <= $contextLimit) {
        return $result;
    }

    try {
        $tokenCount = get_token_count($message, 'cl100k_base');
    } catch (Throwable $e) {
        error_log('Failed to count tokens for oversize detection: ' . $e->getMessage());
        $tokenCount = $approxTokens;
    }

    if ($tokenCount + $reserve <= $contextLimit) {
        return $result;
    }

    try {
        $ragPaths = rag_workspace_paths($config ?? null);
        $requiredDirs = [
            $ragPaths['root'] ?? null,
            $ragPaths['queue'] ?? null,
            $ragPaths['parsed'] ?? null,
            $ragPaths['logs'] ?? null,
            $ragPaths['completed'] ?? null,
            $ragPaths['failed'] ?? null,
        ];
        foreach ($requiredDirs as $dir) {
            if (!$dir) {
                continue;
            }
            if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
                throw new RuntimeException('Unable to create RAG workspace directory: ' . $dir);
            }
            @chmod($dir, 0775);
        }

        $documentName = sprintf('Pasted content %s', date('Y-m-d H:i:s'));
        $parsedPath   = ($ragPaths['parsed'] ?? sys_get_temp_dir()) . '/paste_' . $chat_id . '_' . uniqid('', true) . '.txt';
        if (@file_put_contents($parsedPath, $message) === false) {
            throw new RuntimeException('Failed to persist oversized paste to ' . $parsedPath);
        }

        $maxDbBytes = isset($config['app']['paste_preview_max_bytes'])
            ? (int)$config['app']['paste_preview_max_bytes']
            : (2 * 1024 * 1024);
        if ($maxDbBytes <= 0) {
            $maxDbBytes = 2 * 1024 * 1024;
        }

        $dbContent = $message;
        $previewWasTrimmed = false;
        $byteLength = strlen($message);
        if ($byteLength > $maxDbBytes) {
            $dbContent = mb_strcut($message, 0, $maxDbBytes, 'UTF-8');
            $dbContent = rtrim($dbContent) . "\n\n[Content truncated for preview; full text indexed via RAG.]";
            $previewWasTrimmed = true;
        }

        $documentId = insert_document($user, $chat_id, $documentName, 'text/plain', $dbContent, [
            'compute_tokens' => !$previewWasTrimmed,
            'token_length'   => $tokenCount,
        ]);

        try {
            $stmtMeta = $pdo->prepare("UPDATE document SET full_text_available = 0, source = :source WHERE id = :id");
            $stmtMeta->execute([
                'source' => 'paste',
                'id'     => $documentId,
            ]);
        } catch (Throwable $e) {
            error_log('Failed to update document metadata for oversize paste: ' . $e->getMessage());
        }

        $payload = [
            'document_id'         => (int)$documentId,
            'chat_id'             => $chat_id,
            'user'                => $user,
            'embedding_model'     => 'NHLBI-Chat-workflow-text-embedding-3-large',
            'config_path'         => $config_file,
            'file_path'           => $parsedPath,
            'filename'            => $documentName . '.txt',
            'mime'                => 'text/plain',
            'cleanup_tmp'         => true,
            'original_size_bytes' => $byteLength,
            'parsed_size_bytes'   => $byteLength,
            'queue_timestamp'     => time(),
            'source'              => 'paste',
        ];

        $jobPath = ($ragPaths['queue'] ?? sys_get_temp_dir()) . '/job_' . uniqid('', true) . '.json';
        $encoded = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if ($encoded === false || file_put_contents($jobPath, $encoded) === false) {
            error_log('Failed to enqueue RAG job for oversize paste document_id ' . $documentId);
        }

        $excerptBudget = isset($config['app']['oversize_excerpt_tokens'])
            ? (int)$config['app']['oversize_excerpt_tokens']
            : 1200;
        $excerpt = build_oversize_excerpt($message, $excerptBudget, $tokenCount);

        $placeholder = "Oversized pasted content captured as document \"{$documentName}\" (ID {$documentId}). "
            . "The full submission has been queued for retrieval indexing; the excerpt below is provided for immediate context. "
            . "When replying, acknowledge that the remainder is being processed asynchronously and offer guidance or a brief summary based on this preview. "
            . "Invite the user to follow up once retrieval finishes for deeper analysis.\n\n"
            . $excerpt;

        $result = [
            'was_promoted'       => true,
            'original_prompt'    => $message,
            'model_prompt'       => $placeholder,
            'placeholder_prompt' => $placeholder,
            'document_id'        => (int)$documentId,
            'document_name'      => $documentName,
            'excerpt'            => $excerpt,
        ];
        return $result;
    } catch (Throwable $e) {
        error_log('Unable to promote oversize prompt: ' . $e->getMessage());
        return ['was_promoted' => false];
    }
}

function get_gpt_response($message, $chat_id, $user, $deployment, $custom_config, array $options = []) {
    global $config, $config_file;
    azure_debug_log('    -    ASSISTANTLOG - 1 -', $message);

    $streamOptions = $options['stream'] ?? null;

   $active_config = load_configuration($deployment);
    if (!$active_config) {
        return [
            'deployment' => $deployment,
            'error' => true,
            'message' => 'Invalid deployment configuration.'
        ];
    }

    if (using_mock_completion_backend()) {
        $uiDeployment = ui_deployment_key($active_config);
        $workflowId   = $custom_config['workflowId'] ?? null;
        if (function_exists('mb_substr')) {
            $preview = trim(mb_substr($message, 0, 160));
        } else {
            $preview = trim(substr($message, 0, 160));
        }
        $replyText    = "Automated test reply\n\nPrompt preview: {$preview}";

        if (is_array($streamOptions)) {
            $shouldAbort = isset($streamOptions['should_abort']) && is_callable($streamOptions['should_abort'])
                ? $streamOptions['should_abort']
                : null;
            $chunks = preg_split('/(\s+)/u', $replyText, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
            if (!$chunks) {
                $chunks = [$replyText];
            }
            $aborted = false;
            foreach ($chunks as $chunk) {
                if ($shouldAbort && $shouldAbort()) {
                    stream_emit_event($streamOptions, 'aborted');
                    $aborted = true;
                    break;
                }
                stream_emit_event($streamOptions, 'token', [
                    'text' => $chunk,
                    'mock' => true
                ]);
                usleep(60_000);
            }
            if ($aborted && isset($streamOptions['state']['accumulated'])) {
                $replyText = (string)$streamOptions['state']['accumulated'];
            }
            $finishReason = $aborted ? 'user_cancelled' : 'stop';
            stream_emit_event($streamOptions, 'finish', [
                'finish_reason' => $finishReason
            ]);
        }

        $replyText = strip_stream_stop_sentinel($replyText);
        $replyText = trim_trailing_ellipsis($replyText);

        if (!isset($_SESSION['last_document_snapshot'])) {
            $docs = get_chat_documents($user, $chat_id);
            $snapshot = [];
            foreach ($docs as $docRow) {
                $docIdMeta = (int)($docRow['document_id'] ?? 0);
                if ($docIdMeta <= 0) {
                    continue;
                }
                $isEnabledMeta = !(isset($docRow['document_enabled']) && (int)$docRow['document_enabled'] === 0);
                $snapshot[$docIdMeta] = $isEnabledMeta;
            }
            $_SESSION['last_document_snapshot'] = $snapshot;
        }

        $eid = create_exchange(
            $uiDeployment,
            $chat_id,
            $message,
            $replyText,
            $workflowId,
            null,
            $useRagFlag
        );

        return [
            'eid'        => $eid,
            'deployment' => $uiDeployment,
            'error'      => false,
            'message'    => $replyText,
        ];
    }

    $isAssistant = ($active_config['host'] === 'assistant');

    #print("this is message: ".print_r($message,1)); die();
    #print("this is custom stuff: ".print_r($custom_config,1)); die();
    if ($custom_config['exchange_type'] == 'chat') {
        $msg = get_chat_thread($message, $chat_id, $user, $active_config, $custom_config);
    
    } elseif ($custom_config['exchange_type'] == 'workflow') {
        if (!empty($custom_config['config']) && !empty($custom_config['config']['workflow-default'])) {
            $active_config = $custom_config['config']['workflow-default'];
        } else {
            $active_config = load_configuration($config['azure']['workflow_default']);
        }
        $arr = get_workflow_thread($message, $chat_id, $user, $active_config, $custom_config);
        $active_config = $arr[0];
        $msg = $arr[1];
        #die("THIS IS THE Final WORKFLOW OUTPUT - + +++++++ + " . print_r($arr,1)." ---- \n");
        
    } else {
        return process_api_response('There was an error processing your post. Please contact support.', $active_config, $chat_id, $message, $msg);
   
    }

    if ($active_config['host'] == "Mocha") {
        $response = call_mocha_api($active_config['base_url'], $msg);
    } else {
        if ($isAssistant) {
            $response = call_assistant_api($active_config, $chat_id, $msg);
        } else {
            $callOptions = [];
            if (is_array($streamOptions)) {
                $callOptions['stream'] = $streamOptions;
            }
            $response = call_azure_api($active_config, $chat_id, $msg, $callOptions);
        }
    }
    #echo "<pre>Step get_gpt_response()\n".print_r($response,1)."</pre>"; die();

    return process_api_response($response, $active_config, $chat_id, $message, $msg, $custom_config);
}


/**
 * Constructs the chat thread based on the active configuration.
 *
 * @param string $message The current user message.
 * @param int $chat_id The chat identifier.
 * @param string $user The user identifier.
 * @param array $active_config The active deployment configuration.
 * @return array The messages array to be sent to the API.
 */
function get_chat_thread($message, $chat_id, $user, $active_config, array $custom_config = []) {

    azure_debug_log('    -    ASSISTANTLOG - 2 -', $message);

    if ($active_config['host'] === 'dall-e' || $active_config['host'] === 'gpt-image-1') {
        return array('prompt'=>$message); // Handle dall-E Image Generation Requests
        
    } else {
        // Handle Chat Completion Requests
        return handle_chat_request($message, $chat_id, $user, $active_config, $custom_config);
    }
}

/**
 * Calls the Azure OpenAI API.
 *
 * @param array $active_config The active deployment configuration.
 * @param mixed $msg The message payload.
 * @return string The API response.
 */
function call_azure_api($active_config, $chat_id, $msg, array $options = []) {
    // 1) pull your documents (with token lengths) back out of the DB
    $docs = get_chat_documents($_SESSION['user_data']['userid'], $chat_id);

    // 2) total up all document_token_length
    $doc_tokens = 0; #array_sum(array_column($docs, 'document_token_length'));

    $is_dalle = ($active_config['host'] === 'dall-e' || $active_config['host'] === 'gpt-image-1');

    $streamOptions = $options['stream'] ?? null;

    if ($is_dalle) {
        // dall-E Image Generation Endpoint
        $url = $active_config['base_url'] . "/openai/deployments/" . $active_config['deployment_name'] . "/images/generations?api-version=" . $active_config['api_version'];
        $payload = [
            'model'  => $active_config['model'] ?? 'dall-e',
            'prompt' => $msg['prompt'],
            'n'      => 1,
            'size'   => '1024x1024'
        ];

    } else {
        // Chat Completion Endpoint
        $url = $active_config['base_url'] . "/openai/deployments/" . $active_config['deployment_name'] . "/chat/completions?api-version=" . $active_config['api_version'];

        // Detect GPT-5 family (gpt-5, gpt-5-mini, gpt-5-nano) in the selected deployment/model
        $deployment_str = ($_SESSION['deployment'] ?? '') . ' ' . ($active_config['deployment_name'] ?? '') . ' ' . ($active_config['model'] ?? '');
        $is_gpt5 = (bool)preg_match('/\bgpt-5\b/i', $deployment_str);

        // Common base payload
        $payload = [
            'messages' => $msg
        ];

        if (is_array($streamOptions)) {
            $payload['stream'] = true;
        }

        if (STREAM_STOP_SENTINEL !== '' && !$is_gpt5) {
            $stopList = [
                STREAM_STOP_SENTINEL,
                "\n" . STREAM_STOP_SENTINEL,
                STREAM_STOP_SENTINEL . "\n",
            ];
            if (!empty($payload['stop']) && is_array($payload['stop'])) {
                $stopList = array_merge($payload['stop'], $stopList);
            }
            $payload['stop'] = array_values(array_unique(array_filter($stopList, static function ($value) {
                return is_string($value) && $value !== '';
            })));
        }

        if ($is_gpt5) {
            // === GPT-5 reasoning models ===
            // Do NOT send temperature/top_p/penalties/max_tokens for reasoning models. (Azure docs)
            // Add GPT-5 specific knobs:
            $payload['reasoning_effort'] = $_SESSION['reasoning_effort'] ?? 'low';  // minimal|low|medium|high
            $payload['verbosity']        = $_SESSION['verbosity']        ?? 'low';  // low|medium|high

            #$payload['reasoning_effort'] = $_SESSION['reasoning_effort'] = 'high';  // minimal|low|medium|high
            #$payload['verbosity']        = $_SESSION['verbosity']        = 'high';  // low|medium|high

            if (!empty($active_config['max_completion_tokens'])) {
                $payload['max_completion_tokens'] = min(
                    (int)$active_config['max_completion_tokens'],
                    max(1, (int)$active_config['context_limit'] - (int)$doc_tokens)
                );
            }

        } else {
            // === Non-reasoning models === (your existing behavior)
            $top_p = (preg_match('/o1|o3|o4|5/', $_SESSION['deployment'] ?? '')) ? 1 : 0.95;

            $payload += [
                "temperature"       => (float)($_SESSION['temperature'] ?? 1),
                "frequency_penalty" => 0,
                "presence_penalty"  => 0,
                "top_p"             => $top_p
            ];

            if (!empty($active_config['max_tokens'])) {
                $payload['max_tokens'] = (int)$active_config['max_tokens'];
            }
            if (!empty($active_config['max_completion_tokens'])) {
                $payload['max_completion_tokens'] = min(
                    (int)$active_config['max_completion_tokens'],
                    max(1, (int)$active_config['context_limit'] - (int)$doc_tokens)
                );
                // preserve your previous behavior of bumping temp when using max_completion_tokens
                $payload['temperature'] = 1;
            }
        }
    }

    #die("2. Final payload: ".print_r($payload,1));

    $headers = [
        'Content-Type: application/json',
        'api-key: ' . $active_config['api_key']
    ];
    if (is_array($streamOptions) && !$is_dalle) {
        $headers[] = 'Accept: text/event-stream';
        return execute_api_call_streaming($url, $payload, $headers, $streamOptions, $chat_id, $active_config);
    }
    $response = execute_api_call($url, $payload, $headers, $chat_id);
    return $response;
}

/**
 * Unified handler for Assistant, GPT-IMAGE-1 (base-64) and chat completions.
 *
 * @param string $response      Raw JSON returned by Azure/OpenAI
 * @param array  $active_config Deployment configuration that was used
 * @param int    $chat_id
 * @param string $user_prompt   The user-supplied prompt
 * @param array  $msg_ctx       Messages that were sent to the API
 * @param array  $custom_config Client-side extras (workflow etc.)
 *
 * @return array Canonical structure consumed by your front-end
 */
function process_api_response(
    $response,
    $active_config,
    $chat_id,
    $user_prompt,
    $msg_ctx,
    $custom_config
) {
    /* --------------------------------------------------------------
       Common pre-amble
    -------------------------------------------------------------- */
    $wfId         = $custom_config['workflowId'] ?? '';
    $uiDeployment = ui_deployment_key($active_config);
    $host         = $active_config['host'] ?? '';
    $summaryUser  = $_SESSION['user_data']['userid'] ?? '';
    $oversizeMeta = $GLOBALS['oversize_prompt_context'] ?? null;
    $storedPrompt = (is_array($oversizeMeta) && !empty($oversizeMeta['placeholder_prompt']))
        ? (string)$oversizeMeta['placeholder_prompt']
        : $user_prompt;

    /* small helper: robust URL fetch (uses cURL if available) */
    if (!function_exists('http_fetch_bytes')) {
        function http_fetch_bytes($url, $timeout = 30) {
            if (function_exists('curl_init')) {
                $ch = curl_init($url);
                curl_setopt_array($ch, [
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_FOLLOWLOCATION => true,
                    CURLOPT_TIMEOUT        => $timeout,
                    CURLOPT_CONNECTTIMEOUT => $timeout,
                    CURLOPT_SSL_VERIFYPEER => true,
                    CURLOPT_SSL_VERIFYHOST => 2,
                    CURLOPT_HTTPHEADER     => ['Accept: */*'],
                ]);
                $data = curl_exec($ch);
                $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $err  = curl_error($ch);
                curl_close($ch);
                if ($data === false || $code >= 400) {
                    error_log("http_fetch_bytes failed code=$code err=$err url=$url");
                    return false;
                }
                return $data;
            }
            $ctx = stream_context_create(['http' => ['timeout' => $timeout]]);
            return @file_get_contents($url, false, $ctx);
        }
    }

    /* ========================= 1) ASSISTANT ========================= */
    if ($host === 'assistant') {
        // keep your existing assistant handling with file annotations
        $assistantMsg = $response; // already an assistant message object (array)
        $answer_text  = '';
        $links        = [];
        $seen         = [];

        foreach ($assistantMsg['content'] as $part) {
            if ($part['type'] === 'text') {
                $answer_text .= $part['text']['value'];
                foreach ($part['text']['annotations'] as $ann) {
                    if ($ann['type'] === 'file_path') {
                        $fid = $ann['file_path']['file_id'];
                        if (!isset($seen[$fid])) {
                            $links[]    = fetch_and_save_file($chat_id, $fid, $active_config, $ann['text'] ?? '');
                            $seen[$fid] = true;
                        }
                    }
                }
            } elseif ($part['type'] === 'file_path') {
                $fid = $part['file_path']['file_id'];
                if (!isset($seen[$fid])) {
                    $links[]    = fetch_and_save_file($chat_id, $fid, $active_config);
                    $seen[$fid] = true;
                }
            }
        }

        // strip sandbox links and append our links
        $answer_text = preg_replace('/\[[^\]]+\]\(sandbox:[^)]+\)/i', '', $answer_text);
        if ($links) {
            $answer_text .= "\n\n---\n**Download:**\n";
            foreach ($links as $l) {
                $label = $l['display_name'] ?? $l['filename'];
                $answer_text .= "- [{$label}]({$l['url']})\n";
            }
        }

        $answer_text = trim_trailing_ellipsis($answer_text);
        $eid = create_exchange($uiDeployment, $chat_id, $storedPrompt, $answer_text, $wfId, null, $useRagFlag);
        if (is_array($oversizeMeta) && !empty($oversizeMeta['document_id'])) {
            try {
                attach_document_to_exchange($eid, (int)$oversizeMeta['document_id'], true);
            } catch (Throwable $e) {
                error_log('Failed to link oversize paste document to exchange: ' . $e->getMessage());
            }
        }

        if ($summaryUser !== '' && $chat_id !== '') {
            chat_summary_maybe_enqueue($chat_id, $summaryUser, ['min_exchanges' => 5]);
            register_shutdown_function(function () {
                $cfg = $GLOBALS['config'] ?? [];
                chat_summary_process_pending_jobs($cfg, ['max_jobs' => 1]);
            });
        }

        unset($GLOBALS['oversize_prompt_context']);

        $promptDocsForClient = consume_prompt_documents_for_client();
        $result = [
            'eid'        => $eid,
            'deployment' => $uiDeployment,
            'error'      => false,
            'message'    => $answer_text,
            'links'      => $links
        ];
        if (!empty($promptDocsForClient)) {
            $result['prompt_documents'] = $promptDocsForClient;
        }

        $ragCitationsForClient = export_rag_citations_for_client();
        if (!empty($ragCitationsForClient)) {
            $result['rag_citations'] = $ragCitationsForClient;
            persist_rag_usage_log((int)$eid, (string)$chat_id, (string)$summaryUser);
        } else {
            $fallback = fetch_rag_citations((int)$eid);
            if (!empty($fallback)) {
                $result['rag_citations'] = $fallback;
            }
        }

        return $result;
    }

    /* ================== 2) GPT-IMAGE-1 / DALL·E ==================== */
    if ($host === 'gpt-image-1' || $host === 'dall-e') {
        $data = json_decode($response, true);
        if (!is_array($data)) {
            return [
                'deployment' => $uiDeployment,
                'error'      => true,
                'message'    => 'Invalid JSON from image API'
            ];
        }

        // support both shapes: base64 (gpt-image-1 if response_format=b64_json) or URL
        $b64 = null;
        $url = null;
        if (!empty($data['data']) && is_array($data['data'])) {
            foreach ($data['data'] as $item) {
                if (isset($item['b64_json'])) { $b64 = $item['b64_json']; break; }
                if (isset($item['url']))      { $url = $item['url'];      break; }
            }
        }

        // load bytes
        $bin = null;
        if ($b64 !== null) {
            $bin = base64_decode($b64, true);
            if ($bin === false) {
                return [
                    'deployment' => $uiDeployment,
                    'error'      => true,
                    'message'    => 'Failed to base64-decode image data.'
                ];
            }
        } elseif ($url !== null) {
            $bin = http_fetch_bytes($url);
            if ($bin === false) {
                return [
                    'deployment' => $uiDeployment,
                    'error'      => true,
                    'message'    => 'Failed to fetch image URL from image API.'
                ];
            }
        } else {
            return [
                'deployment' => $uiDeployment,
                'error'      => true,
                'message'    => 'Image API response missing b64_json/url.'
            ];
        }

        // figure out where to write (keep your test path; fallback for dev layout)
        $projectRoot = dirname(__DIR__); // matches your test working code
        $image_dir   = $projectRoot . '/image_gen';
        if (!is_dir($image_dir)) {
            // fallback one level up if needed
            $alt = dirname($projectRoot) . '/image_gen';
            if (is_dir($alt) || @mkdir($alt, 0755, true)) { $image_dir = $alt; }
        }

        $fullsize_dir = $image_dir . '/fullsize';
        $small_dir    = $image_dir . '/small';
        if (!is_dir($fullsize_dir)) @mkdir($fullsize_dir, 0755, true);
        if (!is_dir($small_dir))    @mkdir($small_dir,   0755, true);

        // choose extension; gpt-image-1 typically returns PNG
        $ext       = 'png';
        $unique    = uniqid();
        $imageName = "{$chat_id}-{$unique}.{$ext}";
        $full      = "$fullsize_dir/$imageName";
        $small     = "$small_dir/$imageName";

        if (@file_put_contents($full, $bin) === false) {
            return [
                'deployment' => $uiDeployment,
                'error'      => true,
                'message'    => 'Cannot write full-size image to disk.'
            ];
        }

        // thumbnail (best-effort)
        if (!scale_image_from_path($full, $small, 0.5)) {
            error_log("Thumbnail generation failed for $full");
        }

        $eid = create_exchange(
            $uiDeployment,
            $chat_id,
            $user_prompt,
            '',          // no text body for image gen
            $wfId,
            $imageName,
            $useRagFlag
        );

        /* Return canonical success object ----------------------------------- */
        $promptDocsForClient = consume_prompt_documents_for_client();
        return [
            'eid'            => $eid,
            'deployment'     => $uiDeployment,
            'error'          => false,
            'message'        => 'Image generated successfully.',
            'image_gen_name' => $imageName,
            'prompt_documents' => $promptDocsForClient,
        ];
    }

    /* ========================= 3) COMPLETIONS ======================= */
    $data = json_decode($response, true);

    // 3a) ERROR branch if JSON invalid or API reported an error
    if (!is_array($data)) {
        unset($GLOBALS['oversize_prompt_context']);
        unset($_SESSION['last_document_snapshot']);
        consume_prompt_documents_for_client();
        return [
            'deployment' => $uiDeployment,
            'error'      => true,
            'message'    => 'Invalid JSON from completions API'
        ];
    }
    if (isset($data['error'])) {
        log_error_details($msg_ctx, $user_prompt, $data['error']['message'] ?? 'Unknown error');
        unset($GLOBALS['oversize_prompt_context']);
        unset($_SESSION['last_document_snapshot']);
        consume_prompt_documents_for_client();
        return [
            'deployment' => $uiDeployment,
            'error'      => true,
            'message'    => $data['error']['message'] ?? 'Unknown error'
        ];
    }

    // 3b) Normal success
    $answer_text = $data['choices'][0]['message']['content'] ?? 'No response text found.';
    $answer_text = strip_stream_stop_sentinel($answer_text);
    $answer_text = trim_trailing_ellipsis($answer_text);
    $eid = create_exchange($uiDeployment, $chat_id, $storedPrompt, $answer_text, $wfId, null, $useRagFlag);
    if (is_array($oversizeMeta) && !empty($oversizeMeta['document_id'])) {
        try {
            attach_document_to_exchange($eid, (int)$oversizeMeta['document_id'], true);
        } catch (Throwable $e) {
            error_log('Failed to link oversize paste document to exchange: ' . $e->getMessage());
        }
    }

    if ($summaryUser !== '' && $chat_id !== '') {
        chat_summary_maybe_enqueue($chat_id, $summaryUser, ['min_exchanges' => 5]);
        register_shutdown_function(function () {
            $cfg = $GLOBALS['config'] ?? [];
            chat_summary_process_pending_jobs($cfg, ['max_jobs' => 1]);
        });
    }

    unset($GLOBALS['oversize_prompt_context']);

    $result = [
        'eid'        => $eid,
        'deployment' => $uiDeployment,
        'error'      => false,
        'message'    => $answer_text
    ];
    $promptDocsForClient = consume_prompt_documents_for_client();
    if (!empty($promptDocsForClient)) {
        $result['prompt_documents'] = $promptDocsForClient;
    }

    $ragCitationsForClient = export_rag_citations_for_client();
    if (!empty($ragCitationsForClient)) {
        $result['rag_citations'] = $ragCitationsForClient;
        persist_rag_usage_log((int)$eid, (string)$chat_id, (string)$summaryUser);
    } else {
        $fallback = fetch_rag_citations((int)$eid);
        if (!empty($fallback)) {
            $result['rag_citations'] = $fallback;
        }
    }

    return $result;
}

/**
 * Constructs the message array for Chat Completion.
 *
 * @param string $message The current user message.
 * @param int $chat_id The chat identifier.
 * @param string $user The user identifier.
 * @param array $active_config The active deployment configuration.
 * @return array The messages array for Chat Completion.
 */
function handle_chat_request($message, $chat_id, $user, $active_config, array $custom_config = []) {
    global $config_file;
    azure_debug_log('    -    ASSISTANTLOG - 5 -', $message);

    // 1) build system message
    $system_message = build_system_message($active_config);

    // 1a) Detect and promote oversized pasted prompts into queued documents.
    $promotion = maybe_promote_oversize_prompt($message, $chat_id, $user, $active_config);
    if (!empty($promotion['was_promoted'])) {
        $message = $promotion['model_prompt'] ?? $message;
        $GLOBALS['oversize_prompt_context'] = $promotion;
    } else {
        unset($GLOBALS['oversize_prompt_context']);
    }

    global $config;

    $ragDisableThreshold = 0.85;
    if (isset($config['app']['rag_disable_threshold']) && is_numeric($config['app']['rag_disable_threshold'])) {
        $ragDisableThreshold = (float)$config['app']['rag_disable_threshold'];
    }

    $ragMode = isset($custom_config['rag_mode']) ? (string)$custom_config['rag_mode'] : ($_SESSION['rag_mode'] ?? 'use');
    if ($ragMode !== 'disable') {
        $ragMode = 'use';
    }
    $ragModeOriginal = $ragMode;
    $useRagFlag = ($ragMode === 'use') ? 1 : 0;

    // 2) gather document inventory
    $docs = get_chat_documents($user, $chat_id);
    $libraries = get_chat_libraries($user, $chat_id);
    $ragFullDocMode = false;

    $systemTokens = estimate_messages_tokens($system_message);
    $historyReserve = 2048;
    $availableDocBudget = max(
        0,
        (int)$active_config['context_limit'] - estimate_tokens($message) - $systemTokens - $historyReserve
    );

    $enabledDocTokens = 0;
    foreach ($docs as $docMeta) {
        $docEnabledMeta = true;
        if (isset($docMeta['document_enabled'])) {
            $docEnabledMeta = (int)$docMeta['document_enabled'] === 1 || $docMeta['document_enabled'] === true;
        } elseif (isset($docMeta['enabled'])) {
            $docEnabledMeta = (int)$docMeta['enabled'] === 1 || $docMeta['enabled'] === true;
        }
        if (!$docEnabledMeta) {
            continue;
        }
        $tokensMeta = (int)($docMeta['document_token_length'] ?? 0);
        if ($tokensMeta <= 0 && !empty($docMeta['document_content'])) {
            $tokensMeta = estimate_tokens((string)$docMeta['document_content']);
        }
        $enabledDocTokens += max(0, $tokensMeta);
    }

    $inlineDocThresholdRatio = $ragDisableThreshold;
    $forceInlineDocs = ($enabledDocTokens > 0 && $availableDocBudget > 0 && $enabledDocTokens <= ($availableDocBudget * $inlineDocThresholdRatio));

    $ragOverrideReason = null;
    $disableThreshold = $availableDocBudget * $ragDisableThreshold;
    if ($ragMode === 'disable' && $enabledDocTokens > $disableThreshold) {
        $ragMode = 'use';
        $ragOverrideReason = 'docs_exceed_disable_threshold';
        $useRagFlag = 1;
    }

    // 3) decide whether to inject full documents or rely on RAG
    $document_messages = [];
    $initialDocBudget = max(0, (int)$active_config['context_limit'] - estimate_tokens($message) - 1024); // leave buffer
    $docTokenBudget = $initialDocBudget;
    $docsNeedingRag = [];
    $decisions = [];

    $documentStates = [];
    foreach ($docs as $docMeta) {
        $docIdMeta = (int)($docMeta['document_id'] ?? 0);
        if ($docIdMeta <= 0) {
            continue;
        }
        $docEnabledMeta = true;
        if (isset($docMeta['document_enabled'])) {
            $docEnabledMeta = (int)$docMeta['document_enabled'] === 1 || $docMeta['document_enabled'] === true;
        } elseif (isset($docMeta['enabled'])) {
            $docEnabledMeta = (int)$docMeta['enabled'] === 1 || $docMeta['enabled'] === true;
        }
        $documentStates[$docIdMeta] = $docEnabledMeta;
    }
    $_SESSION['last_document_snapshot'] = $documentStates;

    $libraryStates = [];
    foreach ($libraries as $libraryMeta) {
        $libraryIdMeta = (int)($libraryMeta['library_id'] ?? 0);
        if ($libraryIdMeta <= 0) {
            continue;
        }
        $libraryEnabledMeta = true;
        if (isset($libraryMeta['library_enabled'])) {
            $libraryEnabledMeta = (int)$libraryMeta['library_enabled'] === 1 || $libraryMeta['library_enabled'] === true;
        } elseif (isset($libraryMeta['enabled'])) {
            $libraryEnabledMeta = (int)$libraryMeta['enabled'] === 1 || $libraryMeta['enabled'] === true;
        }
        $libraryStates[$libraryIdMeta] = $libraryEnabledMeta;
    }
    $_SESSION['last_library_snapshot'] = $libraryStates;

    $promptDocumentsForClient = [];
    $imageAttachments = [];

    $inlineCandidates = [];
    $remainingDocs = [];
    foreach ($docs as $doc) {
        $isImage = isset($doc['document_type']) && strpos($doc['document_type'], 'image/') === 0;
        $fullAvailable = !empty($doc['full_text_available']) && !$isImage && !empty($doc['document_content']);
        if ($fullAvailable) {
            $inlineCandidates[] = $doc;
        } else {
            $remainingDocs[] = $doc;
        }
    }

    usort($inlineCandidates, function ($a, $b) {
        $aTokens = (int)($a['document_token_length'] ?? 0);
        $bTokens = (int)($b['document_token_length'] ?? 0);
        if ($aTokens === $bTokens) {
            return ((int)($a['document_id'] ?? 0)) <=> ((int)($b['document_id'] ?? 0));
        }
        return $aTokens <=> $bTokens;
    });

    $orderedDocs = array_merge($inlineCandidates, $remainingDocs);

    foreach ($orderedDocs as $doc) {
        $docId = (int)($doc['document_id'] ?? 0);
        if ($docId <= 0) {
            continue;
        }

        $docName    = (string)($doc['document_name'] ?? ('Document ' . $docId));
        $docType    = (string)($doc['document_type'] ?? '');
        $docSource  = strtolower((string)($doc['document_source'] ?? $doc['source'] ?? ''));
        $docReady   = !empty($doc['document_ready']);
        $docContent = (string)($doc['document_content'] ?? '');
        $docTokens  = (int)($doc['document_token_length'] ?? 0);
        $docEnabled = $documentStates[$docId] ?? true;
        $isImage    = (strpos($docType, 'image/') === 0);

        $fullAvailable = !empty($doc['full_text_available']) && strpos($docType, 'image/') !== 0 && $docContent !== '';
        if ($fullAvailable && $docTokens <= 0 && $docContent !== '') {
            $docTokens = estimate_tokens($docContent);
        }

        if ($docSource === '') {
            if ($isImage) {
                $docSource = 'image';
            } elseif ($fullAvailable) {
                $docSource = 'inline';
            } elseif ($docReady) {
                $docSource = 'rag';
            }
        }

        $decision = [
            'id'                    => $docId,
            'name'                  => $docName,
            'type'                  => $docType,
            'full_text_available'   => (bool)$fullAvailable,
            'document_ready'        => (bool)$docReady,
            'document_token_length' => $docTokens,
            'mode'                  => 'pending',
            'enabled'               => (bool)$docEnabled,
            'source'                => $docSource,
        ];

        $promptDoc = [
            'document_id'                 => $docId,
            'document_name'               => $docName,
            'document_type'               => $docType,
            'document_source'             => $docSource,
            'source'                      => $docSource,
            'document_ready'              => $docReady ? 1 : 0,
            'document_token_length'       => $docTokens,
            'document_deleted'            => isset($doc['document_deleted']) ? (int)$doc['document_deleted'] : 0,
            'document_full_text_available'=> isset($doc['full_text_available']) ? (int)$doc['full_text_available'] : 0,
            'enabled'                     => (bool)$docEnabled,
            'was_enabled'                 => (bool)$docEnabled,
        ];
        if ($isImage && $docContent !== '') {
            $promptDoc['document_text'] = $docContent;
        }
        $promptDocumentsForClient[] = $promptDoc;

        if (!$docEnabled) {
            $decision['mode'] = 'disabled';
            $decision['reason'] = 'manually_disabled';
            $decisions[] = $decision;
            continue;
        }

        if ($ragFullDocMode && !$isImage) {
            $decision['mode'] = 'rag_full';
            $decision['reason'] = 'full_doc_chunks';
            $decisions[] = $decision;
            continue;
        }

        if ($isImage) {
            if ($docContent !== '') {
                $imageAttachments[] = [
                    'document_id'   => $docId,
                    'document_name' => $docName,
                    'document_type' => $docType,
                    'document_source' => $docSource,
                    'document_content' => $docContent,
                ];
                $decision['mode'] = 'image_inline';
                $decision['reason'] = 'embedded';
            } else {
                $decision['mode'] = 'image_missing_content';
                $decision['reason'] = 'missing_content';
            }
            $decisions[] = $decision;
            continue;
        }

        if (in_array($docSource, ['rag', 'paste'], true)) {
            if ($docReady && $ragMode === 'use') {
                $docsNeedingRag[] = $docId;
                if ($forceInlineDocs && !$isImage) {
                    $decision['mode'] = 'rag_full';
                    $decision['reason'] = 'full_doc_chunks';
                    $decisions[] = $decision;
                    continue;
                }
            }
            if ($forceInlineDocs && $fullAvailable && !$isImage) {
                $docSource = 'inline';
                $decision['reason'] = 'inline_for_context';
            } elseif ($docReady) {
                $decision['mode'] = 'rag';
                $decision['reason'] = 'rag_source';
                $decisions[] = $decision;
                continue;
            } else {
                $decision['mode'] = 'pending_index';
                $decision['reason'] = 'rag_source_pending';
                $decisions[] = $decision;
                continue;
            }
        }

        if ($fullAvailable) {
            $header = "Document: {$docName}";
            $headerTokens = estimate_tokens($header . "\n");

            if ($docTokenBudget >= ($headerTokens + $docTokens)) {
                $content = $header . "\n" . $docContent;
                $tokensSpent = $headerTokens + $docTokens;
                $document_messages[] = ['role' => 'system', 'content' => $content];
                $docTokenBudget = max(0, $docTokenBudget - $tokensSpent);

                $decision['mode'] = 'inline';
                $decision['tokens_used'] = $tokensSpent;
                $decision['remaining_budget'] = $docTokenBudget;
                $decisions[] = $decision;
                continue;
            }

            $availableForBody = max(0, $docTokenBudget - $headerTokens);
            if ($availableForBody > 0 && !$docReady) {
                $clip = truncate_document_for_budget($docContent, $availableForBody, $docTokens);
                if ($clip['text'] !== '') {
                    $content = $header . "\n" . $clip['text'];
                    $tokensSpent = $headerTokens + $clip['tokens'];
                    $document_messages[] = ['role' => 'system', 'content' => $content];
                    $docTokenBudget = max(0, $docTokenBudget - $tokensSpent);

                    $decision['mode'] = 'inline_truncated';
                    $decision['tokens_used'] = $tokensSpent;
                    $decision['remaining_budget'] = $docTokenBudget;
                    $decision['truncated'] = true;
                    $decisions[] = $decision;
                    continue;
                }
            }

            if ($docReady && !$forceInlineDocs) {
                $docsNeedingRag[] = $docId;
                $decision['mode'] = 'rag';
                $decision['reason'] = 'token_budget';
            } elseif ($docReady && $forceInlineDocs) {
                $decision['mode'] = 'inline';
                $decision['reason'] = 'inline_for_context';
            } else {
                $decision['mode'] = 'pending_index';
                $decision['reason'] = ($availableForBody <= 0) ? 'no_budget' : 'awaiting_index';
            }

            $decisions[] = $decision;
            continue;
        }

        if ($docReady && !$forceInlineDocs) {
            $docsNeedingRag[] = $docId;
            $decision['mode'] = 'rag';
            $decision['reason'] = 'no_fulltext';
        } elseif ($docReady && $forceInlineDocs) {
            if ($ragMode === 'use') {
                $docsNeedingRag[] = $docId;
                $decision['mode'] = 'rag_full';
                $decision['reason'] = 'full_doc_chunks';
            } else {
                $decision['mode'] = 'inline';
                $decision['reason'] = 'inline_for_context';
            }
        } else {
            $decision['mode'] = 'pending_index';
            $decision['reason'] = 'awaiting_index';
        }

        $decisions[] = $decision;
    }

    $docsNeedingRag = array_values(array_unique(array_filter($docsNeedingRag)));

    foreach ($libraries as $library) {
        $libraryId = (int)($library['library_id'] ?? 0);
        if ($libraryId <= 0) {
            continue;
        }
        $libraryName = (string)($library['document_name'] ?? $library['library_name'] ?? ('Library ' . $libraryId));
        $libraryType = (string)($library['document_type'] ?? $library['library_type'] ?? '');
        $librarySource = strtolower((string)($library['document_source'] ?? $library['library_source'] ?? 'library'));
        $libraryPrompt = trim((string)($library['library_prompt'] ?? $library['prompt'] ?? ''));
        if ($librarySource === '') {
            $librarySource = 'library';
        }
        $libraryReady = !empty($library['document_ready']) || !empty($library['library_ready']);
        $libraryContent = (string)($library['document_content'] ?? $library['library_content'] ?? '');
        $libraryTokens = (int)($library['document_token_length'] ?? $library['library_token_length'] ?? 0);
        if ($libraryTokens <= 0 && $libraryContent !== '') {
            $libraryTokens = estimate_tokens($libraryContent);
        }
        $libraryEnabled = $libraryStates[$libraryId] ?? true;

        $promptDocumentsForClient[] = [
            'attachment_kind'              => 'library',
            'library_id'                   => $libraryId,
            'document_id'                  => null,
            'document_name'                => $libraryName,
            'document_type'                => $libraryType,
            'document_source'              => $librarySource,
            'source'                       => $librarySource,
            'document_ready'               => $libraryReady ? 1 : 0,
            'document_token_length'        => $libraryTokens,
            'document_deleted'             => 0,
            'document_full_text_available' => isset($library['full_text_available']) ? (int)$library['full_text_available'] : 0,
            'enabled'                      => (bool)$libraryEnabled,
            'was_enabled'                  => (bool)$libraryEnabled,
            'library_prompt'               => $libraryPrompt,
        ];

        if (!$libraryEnabled || $libraryContent === '') {
            continue;
        }

        $header = "Library: {$libraryName}";
        $libraryBlock = $header . "\n";
        if ($libraryPrompt !== '') {
            $libraryBlock .= "Library prompt: {$libraryPrompt}\n";
        }
        $libraryBlock .= $libraryContent;

        $headerTokens = estimate_tokens($header . "\n");
        $promptTokens = ($libraryPrompt !== '') ? estimate_tokens("Library prompt: {$libraryPrompt}\n") : 0;
        $totalNeeded = $headerTokens + $promptTokens + $libraryTokens;

        if ($docTokenBudget >= $totalNeeded) {
            $document_messages[] = [
                'role' => 'system',
                'content' => $libraryBlock
            ];
            $docTokenBudget = max(0, $docTokenBudget - $totalNeeded);
            continue;
        }

        $availableForBody = max(0, $docTokenBudget - $headerTokens - $promptTokens);
        if ($availableForBody > 0) {
            $clip = truncate_document_for_budget($libraryContent, $availableForBody, $libraryTokens);
            if ($clip['text'] !== '') {
                $clipBlock = $header . "\n";
                if ($libraryPrompt !== '') {
                    $clipBlock .= "Library prompt: {$libraryPrompt}\n";
                }
                $clipBlock .= $clip['text'];
                $document_messages[] = [
                    'role' => 'system',
                    'content' => $clipBlock
                ];
                $docTokenBudget = max(0, $docTokenBudget - ($headerTokens + $promptTokens + (int)$clip['tokens']));
            }
        }
    }

    $_SESSION['last_document_strategy'] = [
        'initial_budget'  => $initialDocBudget,
        'remaining_budget'=> $docTokenBudget,
        'documents'       => $decisions,
        'rag_document_ids'=> $docsNeedingRag,
        'rag_opted_out'   => ($ragMode === 'disable') ? 1 : 0,
        'rag_overridden'  => (int)($ragOverrideReason !== null),
        'rag_override_reason' => $ragOverrideReason,
    ];
    $GLOBALS['last_prompt_documents_details'] = $promptDocumentsForClient;

    $shouldRunRag = $ragMode === 'use' && !empty($docsNeedingRag);
    $ragFullDocMode = $shouldRunRag && $forceInlineDocs;

    if ($shouldRunRag) {
        $userForIndex = $_SESSION['user_data']['userid'] ?? $user;
        $ragOptions = [];
        if ($ragFullDocMode) {
            $ragOptions['mode'] = 'full_document_chunks';
            $ragOptions['max_chunks'] = 99999;
            $ragOptions['max_context_tokens'] = max(0, $initialDocBudget);
        }
        $ragResponse = run_rag($message, $chat_id, $userForIndex, $config_file, 20, $docsNeedingRag, $ragOptions);

        error_log("RAG CMD: {$ragResponse['cmd']}");
        error_log("RAG RC: {$ragResponse['rc']}");
        error_log("RAG STDOUT (first 800): " . substr($ragResponse['stdout'], 0, 800));
        error_log("RAG STDERR (first 800): " . substr($ragResponse['stderr'] ?? '', 0, 800));
        error_log("RAG MODE: " . ($ragOptions['mode'] ?? 'rag') . " docs=" . json_encode($docsNeedingRag));

        if ($ragResponse['rc'] === 0 && is_array($ragResponse['json']) && !empty($ragResponse['json']['ok'])) {
            if ($ragFullDocMode) {
                $chunkLines = [];
                $chunks = $ragResponse['json']['chunks'] ?? [];
                if (is_array($chunks) && !empty($chunks)) {
                    foreach ($chunks as $chunk) {
                        $line = '';
                        if (!empty($chunk['content'])) {
                            $line = (string)$chunk['content'];
                        } else {
                            $fname = $chunk['filename'] ?? ($chunk['document_id'] ? ('doc-' . $chunk['document_id']) : 'document');
                            $bits = [];
                            if (isset($chunk['chunk_index'])) {
                                $bits[] = 'chunk ' . $chunk['chunk_index'];
                            }
                            if (!empty($chunk['section'])) {
                                $bits[] = 'sec. ' . $chunk['section'];
                            }
                            $cite = '【' . $fname;
                            if (!empty($bits)) {
                                $cite .= ', ' . implode(', ', $bits);
                            }
                            $cite .= '】';
                            $line = trim($cite . ' ' . ($chunk['excerpt'] ?? ''));
                        }
                        $line = trim((string)$line);
                        if ($line === '') {
                            continue;
                        }
                        $chunkLines[] = $line;
                    }
                }

                if (!empty($chunkLines)) {
                    $block = "----- RAG CONTEXT BEGIN -----\n" . implode("\n\n", $chunkLines) . "\n----- RAG CONTEXT END -----";
                    $document_messages[] = [
                        'role'    => 'system',
                        'content' => $block
                    ];
                    $docTokenBudget = max(0, $docTokenBudget - estimate_tokens($block));
                } elseif (!empty($ragResponse['json']['augmented_prompt'])) {
                    $document_messages[] = [
                        'role'    => 'system',
                        'content' => $ragResponse['json']['augmented_prompt']
                    ];
                    $docTokenBudget = max(0, $docTokenBudget - estimate_tokens($ragResponse['json']['augmented_prompt']));
                }
            } elseif (!$ragFullDocMode && !empty($ragResponse['json']['augmented_prompt'])) {
                $message = $ragResponse['json']['augmented_prompt'];
            }
            $_SESSION['last_rag_citations'] = $ragResponse['json']['citations'] ?? [];
            $_SESSION['last_rag_meta'] = [
                'top_k'           => $ragResponse['payload']['top_k'] ?? null,
                'latency_ms'      => $ragResponse['json']['latency_ms'] ?? null,
                'embedding_model' => $ragResponse['json']['embedding_model_used'] ?? ($ragResponse['json']['embedding_model'] ?? null),
                'mode'            => $ragFullDocMode ? 'full_document_chunks' : 'rag',
            ];
        } else {
            error_log("RAG retrieve failed; falling back to raw message");
            unset($_SESSION['last_rag_citations'], $_SESSION['last_rag_meta']);
        }
    } else {
        unset($_SESSION['last_rag_citations'], $_SESSION['last_rag_meta']);
    }

    $summary_message = chat_summary_format_message($chat_id, $user);
    $summary_block = [];
    if ($summary_message) {
        $summaryTokens = estimate_tokens($summary_message['content']);
        $docTokenBudget = max(0, $docTokenBudget - $summaryTokens);
        $summary_block[] = $summary_message;
    }

    $tokensUsedByDocs = max(0, $initialDocBudget - $docTokenBudget);

    // 4) pull chat history, *reserving* doc_tokens still available
    $context_messages = retrieve_context_messages(
        $chat_id,
        $user,
        $active_config,
        $message,
        $reserved_tokens = $tokensUsedByDocs
    );

    // 5) stitch everything together
    $userMessagePayload = ['role' => 'user'];
    if (!empty($imageAttachments)) {
        $contentParts = [
            [
                'type' => 'text',
                'text' => $message
            ]
        ];
        $imageIndex = 1;
        foreach ($imageAttachments as $attachment) {
            $imageData = $attachment['document_content'] ?? '';
            if ($imageData === '') {
                continue;
            }
            $attachmentName = $attachment['document_name'] ?? ('Image ' . $imageIndex);
            $contentParts[] = [
                'type' => 'text',
                'text' => "\n\nImage attachment #{$imageIndex}: {$attachmentName}"
            ];
            $contentParts[] = [
                'type' => 'image_url',
                'image_url' => [
                    'url' => $imageData
                ]
            ];
            $imageIndex++;
        }
        if (!empty($imageAttachments)) {
            $sampleImage = substr($imageAttachments[0]['document_content'] ?? '', 0, 120);
            $debugMessage = '[SMILES DEBUG] imageAttachments count=' . count($imageAttachments) . ' sample=' . $sampleImage;
            if (function_exists('smiles_debug_log')) {
                smiles_debug_log($debugMessage);
            } else {
                error_log($debugMessage);
            }
        }

        if ($imageIndex > 1) {
            $userMessagePayload['content'] = $contentParts;
        } else {
            $userMessagePayload['content'] = $message;
        }
    } else {
        $userMessagePayload['content'] = $message;
    }

    $messages = array_merge(
        $system_message,
        $document_messages,
        $summary_block,
        $context_messages,
        [$userMessagePayload]
    );
    return $messages;
}

/**
 * Executes an API call using cURL.
 *
 * @param string $url The API endpoint URL.
 * @param array $payload The JSON payload to send.
 * @param array $headers The HTTP headers.
 * @return string The API response.
 */
function execute_api_call($url, $payload, $headers, $chat_id = '') {
    
    $_SESSION['api_endpoint'] = $url;
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);

    $response = curl_exec($ch);
    // Uncomment for debugging
    #print($response); die();

    if (curl_errno($ch)) {
        error_log('Curl error: ' . curl_error($ch));
        print('Curl error: ' . curl_error($ch));
        die("DEAD BECAUSE OF AN ERROR");
    }

    curl_close($ch);
    // Uncomment for debugging
    // print("GOT TO THE GET_EXECUTE API CALL FUNCTION");
    return $response;
}

function execute_api_call_streaming($url, array $payload, array $headers, array &$streamOptions, $chat_id = '', array $active_config = []) {
    if (!isset($streamOptions['state']) || !is_array($streamOptions['state'])) {
        $streamOptions['state'] = [];
    }
    if (!isset($streamOptions['state']['tool_calls']) || !is_array($streamOptions['state']['tool_calls'])) {
        $streamOptions['state']['tool_calls'] = [];
    }

    $ch = curl_init();
    $jsonPayload = json_encode($payload);
    $rawStreamData = '';

    $buffer = '';
    $metadata = [
        'id'            => null,
        'created'       => null,
        'model'         => $active_config['model'] ?? ($active_config['deployment_name'] ?? ''),
        'finish_reason' => null,
        'usage'         => null,
    ];
    $sentinel = STREAM_STOP_SENTINEL;
    $finishEmitted = false;
    $heartbeatInterval = isset($streamOptions['heartbeat_interval'])
        ? max(1, (int)$streamOptions['heartbeat_interval'])
        : 8;
    $lastHeartbeat = microtime(true);
    $shouldAbort = (isset($streamOptions['should_abort']) && is_callable($streamOptions['should_abort']))
        ? $streamOptions['should_abort']
        : null;
    $accumulated = isset($streamOptions['state']['accumulated']) && is_string($streamOptions['state']['accumulated'])
        ? $streamOptions['state']['accumulated']
        : '';
    $streamOptions['state']['accumulated'] = $accumulated;
    $aborted = false;

    $emit = function (string $type, array $data = []) use (&$streamOptions) {
        stream_emit_event($streamOptions, $type, $data);
    };

    $stripTrailingSentinel = static function (string $text) use ($sentinel): array {
        if ($sentinel === '') {
            return [$text, false];
        }

        $variants = [
            $sentinel,
            $sentinel . "\n",
            $sentinel . "\r\n",
            "\n" . $sentinel,
            "\r\n" . $sentinel,
            "\n" . $sentinel . "\n",
            "\r\n" . $sentinel . "\r\n",
        ];

        foreach ($variants as $variant) {
            if ($variant === '') {
                continue;
            }
            if (str_ends_with($text, $variant)) {
                $trimmed = substr($text, 0, -strlen($variant));
                return [rtrim($trimmed, "\r\n"), true];
            }
        }

        return [$text, false];
    };

    $extractDeltaText = static function ($content) {
        if (is_string($content)) {
            return $content;
        }

        $text = '';
        if (is_array($content)) {
            foreach ($content as $fragment) {
                if (is_string($fragment)) {
                    $text .= $fragment;
                } elseif (is_array($fragment)) {
                    if (isset($fragment['text']) && is_string($fragment['text'])) {
                        $text .= $fragment['text'];
                    } elseif (isset($fragment['text']) && is_array($fragment['text']) && isset($fragment['text']['content']) && is_string($fragment['text']['content'])) {
                        $text .= $fragment['text']['content'];
                    } elseif (isset($fragment['content']) && is_string($fragment['content'])) {
                        $text .= $fragment['content'];
                    }
                }
            }
        }

        return $text;
    };

    curl_setopt_array($ch, [
        CURLOPT_URL            => $url,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $jsonPayload,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_RETURNTRANSFER => false,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_HEADER         => false,
        CURLOPT_WRITEFUNCTION  => function ($chRef, $data) use (&$buffer, &$metadata, &$accumulated, &$streamOptions, $emit, &$lastHeartbeat, $heartbeatInterval, $shouldAbort, &$aborted, $extractDeltaText, $stripTrailingSentinel, &$finishEmitted, $sentinel, &$rawStreamData) {
            if ($data === '') {
                return 0;
            }

            $buffer .= $data;
            $rawStreamData .= $data;
            $buffer = str_replace(["\r\n", "\r"], "\n", $buffer);

            while (($pos = strpos($buffer, "\n\n")) !== false) {
                $rawEvent = substr($buffer, 0, $pos);
                $buffer = substr($buffer, $pos + 2);
                $rawEvent = trim($rawEvent);
                if ($rawEvent === '') {
                    continue;
                }

                $eventName = 'message';
                $dataLines = [];
                foreach (explode("\n", $rawEvent) as $line) {
                    if ($line === '' || $line[0] === ':') {
                        continue;
                    }
                    if (str_starts_with($line, 'event:')) {
                        $eventName = trim(substr($line, 6));
                    } elseif (str_starts_with($line, 'data:')) {
                        $dataLines[] = ltrim(substr($line, 5));
                    }
                }

                $eventPayload = trim(implode("\n", $dataLines));
                if ($eventPayload === '') {
                    continue;
                }
                if ($eventPayload === '[DONE]') {
                    if ($metadata['finish_reason'] === null) {
                        $metadata['finish_reason'] = $aborted ? 'user_cancelled' : 'stop';
                        $emit('finish', ['finish_reason' => $metadata['finish_reason']]);
                        $finishEmitted = true;
                        $streamOptions['state']['finish_reason'] = $metadata['finish_reason'];
                    }
                    continue;
                }

                $decoded = json_decode($eventPayload, true);
                if (!is_array($decoded)) {
                    continue;
                }

                if (isset($decoded['id'])) {
                    $metadata['id'] = $decoded['id'];
                }
                if (isset($decoded['created'])) {
                    $metadata['created'] = $decoded['created'];
                }
                if (isset($decoded['model'])) {
                    $metadata['model'] = $decoded['model'];
                }
                if (isset($decoded['usage'])) {
                    $metadata['usage'] = $decoded['usage'];
                }

                $choice = $decoded['choices'][0] ?? null;
                if (is_array($choice)) {
                    $delta = $choice['delta'] ?? [];
                    $textRaw = '';
                    if (isset($delta['content'])) {
                        $textRaw = $extractDeltaText($delta['content']);
                    }

                    $candidate = $accumulated . $textRaw;
                    [$cleanCandidate, $sentinelHit] = $stripTrailingSentinel($candidate);
                    $previousAccumulated = $accumulated;
                    $accumulated = $cleanCandidate;
                    $streamOptions['state']['accumulated'] = $accumulated;

                    $shouldEmitToken = ($textRaw !== '') || $sentinelHit;
                    if ($shouldEmitToken) {
                        $prevLen = strlen($previousAccumulated);
                        $currLen = strlen($accumulated);
                        $deltaToEmit = '';
                        if ($currLen >= $prevLen) {
                            $deltaToEmit = substr($accumulated, $prevLen);
                            if ($deltaToEmit === false) {
                                $deltaToEmit = '';
                            }
                        }
                        $emit('token', [
                            'text' => $deltaToEmit,
                            'accumulated' => $accumulated
                        ]);
                    }

                    if ($sentinelHit && !$finishEmitted) {
                        $metadata['finish_reason'] = 'stop';
                        $emit('finish', [
                            'finish_reason' => 'stop',
                            'origin' => 'sentinel'
                        ]);
                        $finishEmitted = true;
                        $streamOptions['state']['finish_reason'] = 'stop';
                    }

                    if (isset($delta['reasoning_content']) && is_array($delta['reasoning_content'])) {
                        foreach ($delta['reasoning_content'] as $reasoningChunk) {
                            if (($reasoningChunk['type'] ?? '') === 'output_text') {
                                $emit('reasoning', [
                                    'text' => (string)($reasoningChunk['text'] ?? ''),
                                    'raw'  => $reasoningChunk
                                ]);
                            }
                        }
                    }

                    if (!empty($choice['delta']['tool_calls']) && is_array($choice['delta']['tool_calls'])) {
                        foreach ($choice['delta']['tool_calls'] as $toolCall) {
                            $emit('tool_call', $toolCall);
                        }
                    }

                    if (isset($choice['delta']['role']) && $choice['delta']['role'] === 'assistant') {
                        // role announcement; nothing to emit
                    }

                    if (isset($choice['finish_reason']) && $choice['finish_reason'] !== null) {
                        $metadata['finish_reason'] = $choice['finish_reason'];
                        $emit('finish', ['finish_reason' => $metadata['finish_reason']]);
                        $finishEmitted = true;
                        $streamOptions['state']['finish_reason'] = $metadata['finish_reason'];
                    }
                }
            }

            $now = microtime(true);
            if ($heartbeatInterval > 0 && ($now - $lastHeartbeat) >= $heartbeatInterval) {
                $emit('heartbeat', ['timestamp' => time()]);
                $lastHeartbeat = $now;
            }

            if ($shouldAbort && $shouldAbort()) {
                $emit('aborted', []);
                $aborted = true;
                return 0;
            }

            return strlen($data);
        },
    ]);

    curl_setopt($ch, CURLOPT_NOPROGRESS, false);
    curl_setopt($ch, CURLOPT_PROGRESSFUNCTION, function($resource, $downloadSize, $downloaded, $uploadSize, $uploaded) use ($shouldAbort, &$lastHeartbeat, $heartbeatInterval, $emit, &$aborted) {
        $now = microtime(true);
        if ($heartbeatInterval > 0 && ($now - $lastHeartbeat) >= $heartbeatInterval) {
            $emit('heartbeat', ['timestamp' => time()]);
            $lastHeartbeat = $now;
        }

        if ($shouldAbort && $shouldAbort()) {
            $emit('aborted', []);
            $aborted = true;
            return 1;
        }
        return 0;
    });

    $success = curl_exec($ch);
    $curlErrNo = curl_errno($ch);
    $curlError = curl_error($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($shouldAbort && $shouldAbort()) {
        $aborted = true;
    }

    if ($curlErrNo && !$aborted) {
        throw new RuntimeException('Curl error: ' . $curlError);
    }

    if ($status >= 400 && !$aborted) {
        $debugMessage = '[SMILES DEBUG] streaming HTTP ' . $status . ' chat=' . $chat_id . ' body=' . substr($rawStreamData, 0, 500);
        if (function_exists('smiles_debug_log')) {
            smiles_debug_log($debugMessage);
        } else {
            error_log($debugMessage);
        }
        throw new RuntimeException("Streaming API HTTP {$status} (chat {$chat_id})");
    }

    $finalFinish = $metadata['finish_reason'] ?? null;
    if ($finalFinish === null) {
        $finalFinish = $aborted ? 'user_cancelled' : 'stop';
        $emit('finish', ['finish_reason' => $finalFinish]);
        $finishEmitted = true;
        $streamOptions['state']['finish_reason'] = $finalFinish;
    }

    $finalText = $streamOptions['state']['accumulated'] ?? $accumulated;
    $finalText = strip_stream_stop_sentinel($finalText);
    $streamOptions['state']['accumulated'] = $finalText;
    $result = [
        'id'        => $metadata['id'] ?? ('stream-' . bin2hex(random_bytes(6))),
        'object'    => 'chat.completion',
        'created'   => $metadata['created'] ?? time(),
        'model'     => $metadata['model'] ?? '',
        'choices'   => [[
            'index'         => 0,
            'message'       => [
                'role'    => 'assistant',
                'content' => (string)$finalText,
            ],
            'finish_reason' => $finalFinish,
        ]],
    ];

    if (!empty($streamOptions['state']['tool_calls'])) {
        $result['choices'][0]['message']['tool_calls'] = $streamOptions['state']['tool_calls'];
    }

    if (!empty($metadata['usage'])) {
        $result['usage'] = $metadata['usage'];
    }

    if ($aborted) {
        $streamOptions['state']['aborted'] = true;
    }
    $streamOptions['state']['finish_reason'] = $finalFinish;

    $tailPreview = mb_substr($finalText, max(0, mb_strlen($finalText, 'UTF-8') - 32), null, 'UTF-8');
    error_log(sprintf(
        'stream complete finish=%s aborted=%s len=%d tail=%s',
        $finalFinish,
        $aborted ? 'yes' : 'no',
        mb_strlen($finalText, 'UTF-8'),
        json_encode($tailPreview)
    ));

    return json_encode($result);
}

/**
 * Retrieves and formats recent chat messages within the context limit.
 *
 * @param int $chat_id The chat identifier.
 * @param string $user The user identifier.
 * @param array $active_config The active deployment configuration.
 * @param string $message The current user message.
 * @return array The formatted context messages.
 */
function retrieve_context_messages(
    $chat_id,
    $user,
    $active_config,
    $message,
    $reserved_tokens = 0           // ← new parameter
) {
    $context_limit   = (int)$active_config['context_limit'];
    $token_budget    = $context_limit - $reserved_tokens;
    $recent_messages = get_recent_messages($chat_id, $user);
    $total_tokens    = estimate_tokens($message);
    $formatted       = [];

    foreach (array_reverse($recent_messages) as $msg) {
        if (stristr($msg['deployment'],'dall-e')) {
            $msg['reply_token_length'] = 0;
        }
        $needed = $msg['prompt_token_length']
                + $msg['reply_token_length']
                + 8; // 4 tokens × 2 messages

        if ($total_tokens + $needed > $token_budget) {
            break;
        }
        $formatted[] = ['role' => 'assistant', 'content' => $msg['reply']];
        $formatted[] = ['role' => 'user',      'content' => $msg['prompt']];
        $total_tokens += $needed;
    }

    return array_reverse($formatted);
}
