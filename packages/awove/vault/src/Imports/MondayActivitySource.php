<?php

namespace Awove\Vault\Imports;

use App\Integrations\Monday\ReadOnlyClient;
use Awove\Core\Imports\SourceActivityOriginals;
use Illuminate\Http\Request;

/** Two exact bounded reads under the original grant. No CLI, queue, source cursor or body staging. */
class MondayActivitySource
{
    private const QUERY = 'query BaseCrmVaultActivityPage($boards:[ID!]!,$items:[ID!]!,$from:ISO8601DateTime!,$to:ISO8601DateTime!,$page:Int!,$limit:Int!) { me { account { id } } version { value } boards(ids:$boards,limit:1,state:all) { id activity_logs(item_ids:$items,from:$from,to:$to,page:$page,limit:$limit) { id event entity user_id created_at account_id data } } }';

    private const BOARD_QUERY = 'query BaseCrmVaultBoardActivityPage($boards:[ID!]!,$from:ISO8601DateTime!,$to:ISO8601DateTime!,$page:Int!,$limit:Int!) { me { account { id } } version { value } boards(ids:$boards,limit:1,state:all) { id activity_logs(from:$from,to:$to,page:$page,limit:$limit) { id event entity user_id created_at account_id data } } }';

    public function __construct(private MondaySource $transport) {}

    public function fetch(Request $request, MondayActivityCatalog $catalog, int $page): array
    {
        abort_unless(ImportWindow::require($request)->expiresAt->greaterThan(now()->addSeconds(45)), 423);
        $m = $catalog->data();
        $s = $m['shards'][$page];
        $expected = $catalog->page($page)['events'];
        $board = $m['version'] === 2 && $s['selector_kind'] === 'board';
        $query = $board ? self::BOARD_QUERY : self::QUERY;
        $variables = ['boards' => [$s['board_id']], ...$board ? [] : ['items' => [$s['item_id']]],
            'from' => $s['from'], 'to' => $s['to'], 'page' => $s['page'], 'limit' => $s['limit']];
        $first = $this->rows($this->transport->query($request, $query, $variables), $m, $s, $expected);
        $second = $this->rows($this->transport->query($request, $query, $variables), $m, $s, $expected);
        MondaySourceFailure::check($first === $second, 'source_mismatch');
        $catalog->data();
        ImportWindow::require($request);

        return $second;
    }

    private function rows(#[\SensitiveParameter] array $data, array $m, array $s, array $expected): array
    {
        MondaySourceFailure::check(($data['me']['account']['id'] ?? null) === $m['account_id'] && ($data['version']['value'] ?? null) === ReadOnlyClient::API_VERSION
            && is_array($data['boards'] ?? null) && count($data['boards']) === 1 && ($data['boards'][0]['id'] ?? null) === $s['board_id']
            && is_array($data['boards'][0]['activity_logs'] ?? null) && array_is_list($data['boards'][0]['activity_logs'])
            && count($data['boards'][0]['activity_logs']) === count($expected), 'source_mismatch');
        $result = [];
        foreach ($data['boards'][0]['activity_logs'] as $i => $row) {
            MondaySourceFailure::check(is_array($row) && count($row) === 7 && array_key_exists('data', $row) && is_string($row['data']), 'source_mismatch');
            $meta = array_intersect_key($row, array_flip(['id', 'event', 'entity', 'user_id', 'created_at', 'account_id']));
            try {
                $original = SourceActivityOriginals::from(['metadata' => $meta, 'data' => $row['data']]);
                MondaySourceFailure::check($original->metadata() === $expected[$i]['context']['metadata'], 'source_mismatch');
                $result[] = $original->original();
            } catch (\InvalidArgumentException) {
                MondaySourceFailure::check(false, 'source_mismatch');
            }
        }

        return $result;
    }
}
