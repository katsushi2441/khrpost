<?php
/**
 * Kurage HR Post（khrpost）— MCP サーバー（手元の PC に置くブリッジ・1ファイル・依存ライブラリなし・2026-12-05）。
 *
 * サーバーに置いた khrpost.php の AI の窓口（?api=mcp）を、HTTPS 越しに Claude Code / Claude Desktop / Codex などの AI につなぐ。
 * AI は読むだけ：職の一覧（充足・担当者・スコア）・欠員の職・職の職務／職責／目標と前任までの記録（引き継ぎ）。
 * 職・任命・職務・タスクを書き換える口は無い。呼び出しはサーバーの khrpost_data/api_log.json に残る。
 *
 * サーバー側の準備: khrpost_config.php に合言葉を入れる（未定義・空なら窓口は閉じている）
 *   define('KHP_API_TOKEN', '（php -r "echo bin2hex(random_bytes(32));" で作った文字列）');
 *
 * 手元の PC での登録（Claude Code）:
 *   claude mcp add khrpost \
 *     -e KHP_URL=https://example.co.jp/hr/khrpost.php \
 *     -e KHP_TOKEN=（サーバーに入れた合言葉） \
 *     -- php /path/to/khrpost_mcp.php
 *
 * AI の名前を記録に残すとき: KHP_AGENT=Claude
 * プロトコル: MCP stdio transport（JSON-RPC 2.0・1行1メッセージ）。
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$URL = (getenv('KHP_URL') ? getenv('KHP_URL') : '');
$TOKEN = (getenv('KHP_TOKEN') ? getenv('KHP_TOKEN') : '');
$AGENT = (getenv('KHP_AGENT') ? getenv('KHP_AGENT') : 'AI');

if ($URL === '' || $TOKEN === '') {
    fwrite(STDERR, "KHP_URL と KHP_TOKEN を環境変数で渡してください。\n例: claude mcp add khrpost -e KHP_URL=https://example.co.jp/hr/khrpost.php -e KHP_TOKEN=xxxx -- php " . __FILE__ . "\n");
    exit(1);
}
if (stripos($URL, 'https://') !== 0 && stripos($URL, 'http://127.0.0.1') !== 0 && stripos($URL, 'http://localhost') !== 0) {
    fwrite(STDERR, "KHP_URL は https:// で指定してください（合言葉が平文で流れるため）。\n");
    exit(1);
}

function khp_bridge_api($cmd, $args)
{
    $ch = curl_init($GLOBALS['URL'] . (strpos($GLOBALS['URL'], '?') === false ? '?' : '&') . 'api=mcp');
    curl_setopt_array($ch, array(
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode(array('cmd' => $cmd, 'args' => $args ? $args : new stdClass(), 'agent' => $GLOBALS['AGENT']), JSON_UNESCAPED_UNICODE),
        CURLOPT_HTTPHEADER => array('Content-Type: application/json', 'X-KHP-Token: ' . $GLOBALS['TOKEN']),
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_FOLLOWLOCATION => false,
    ));
    $body = curl_exec($ch); $err = curl_error($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    if ($body === false) { return array(false, 'サーバーにつながりません: ' . $err); }
    $j = json_decode((string)$body, true);
    if (!is_array($j)) { return array(false, 'API の応答が JSON ではありません（HTTP ' . $code . '）。KHP_URL が khrpost.php を指しているか、設定に KHP_API_TOKEN があるかを確かめてください。'); }
    if (empty($j['ok'])) { return array(false, isset($j['error']) ? (string)$j['error'] : 'エラー（HTTP ' . $code . '）'); }
    return array(true, json_encode($j['result'], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
}

function khp_schema_($props, $req = array()) { return array('type' => 'object', 'properties' => $props ? $props : new stdClass(), 'required' => $req); }
function khp_s($d) { return array('type' => 'string', 'description' => $d); }
$PID = array('type' => 'integer', 'description' => '職の id（hr_posts の id）');
$TOOLS = array(
    array('name' => 'hr_posts', 'description' => '職（ポジション）の一覧。充足（欠員・充足・定員超え）・いまの担当者・目標の達成率の平均（スコア）と等級。', 'inputSchema' => khp_schema_(array())),
    array('name' => 'hr_vacant', 'description' => 'いま欠員になっている職。', 'inputSchema' => khp_schema_(array())),
    array('name' => 'hr_post', 'description' => '職1件の職務・職責・目標と達成率、最近のタスク（やること／やったこと・記録した人）、任命の履歴。', 'inputSchema' => khp_schema_(array('post_id' => $PID, 'limit' => array('type' => 'integer', 'description' => 'タスクの件数（既定20・最大100）')), array('post_id'))),
    array('name' => 'hr_handover', 'description' => '引き継ぎ用。職1件の職務・職責・目標と、前任を含むすべてのタスクの記録（新しい順・500件まで）と任命の履歴。後任が職を理解するために読む。', 'inputSchema' => khp_schema_(array('post_id' => $PID), array('post_id'))),
);
$MAP = array('hr_posts' => 'posts', 'hr_vacant' => 'vacant', 'hr_post' => 'post', 'hr_handover' => 'handover');

function khp_reply($id, $result) { fwrite(STDOUT, json_encode(array('jsonrpc' => '2.0', 'id' => $id, 'result' => $result), JSON_UNESCAPED_UNICODE) . "\n"); fflush(STDOUT); }
function khp_reply_err($id, $code, $msg) { fwrite(STDOUT, json_encode(array('jsonrpc' => '2.0', 'id' => $id, 'error' => array('code' => $code, 'message' => $msg)), JSON_UNESCAPED_UNICODE) . "\n"); fflush(STDOUT); }

while (($line = fgets(STDIN)) !== false) {
    $line = trim($line);
    if ($line === '') { continue; }
    $m = json_decode($line, true);
    if (!is_array($m)) { khp_reply_err(null, -32700, 'Parse error'); continue; }
    $id = isset($m['id']) ? $m['id'] : null;
    $method = isset($m['method']) ? (string)$m['method'] : '';
    if ($id === null) { continue; }
    switch ($method) {
        case 'initialize':
            khp_reply($id, array('protocolVersion' => isset($m['params']['protocolVersion']) ? (string)$m['params']['protocolVersion'] : '2025-06-18', 'capabilities' => array('tools' => new stdClass()),
                'serverInfo' => array('name' => 'khrpost', 'version' => '1.0.0'),
                'instructions' => 'Kurage HR Post（職を主役にした職務・目標・タスクの管理）を読むだけの窓口です。後任が「この職で前任が何をしてきたか」を読んで引き継ぎの要点をまとめる、欠員の職を確かめる、といった使い方をします。職・任命・職務・タスクの書き換えはできません。呼び出しはサーバーに記録されます。'));
            break;
        case 'ping': khp_reply($id, array()); break;
        case 'tools/list': khp_reply($id, array('tools' => $TOOLS)); break;
        case 'tools/call':
            $name = isset($m['params']['name']) ? (string)$m['params']['name'] : '';
            $args = isset($m['params']['arguments']) ? (array)$m['params']['arguments'] : array();
            if (!isset($MAP[$name])) { khp_reply($id, array('content' => array(array('type' => 'text', 'text' => 'この道具は使えません: ' . $name)), 'isError' => true)); break; }
            list($ok, $text) = khp_bridge_api($MAP[$name], $args);
            khp_reply($id, array('content' => array(array('type' => 'text', 'text' => $text)), 'isError' => !$ok));
            break;
        default: khp_reply_err($id, -32601, 'Method not found: ' . $method);
    }
}
