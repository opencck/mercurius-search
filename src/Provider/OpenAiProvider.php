<?php

declare(strict_types=1);

namespace Mercurius\Search\Provider;

use Amp\Cancellation;
use Amp\Http\Client\HttpClient;
use Amp\Http\Client\Request;
use Mercurius\Search\Internal\Ask;
use Mercurius\Search\Internal\Json;
use Mercurius\Search\SearchHit;
use Mercurius\Search\SearchProvider;
use Mercurius\Search\SearchResult;
use Mercurius\Search\SearchUsage;
use SensitiveParameter;

/**
 * Search through a model of OpenAI by an API key with the web search tool of the Responses API: an answer and the
 * pages it cites (url_citation). Costs a model call and the search tool on top of it.
 *
 * ref: references/hermes-agent/plugins/web/xai/provider.py@e96221fa:L195-L207 (_collect_output_text) — the answer is
 *      the output_text of the message items, the pages are their url_citation annotations; Grok asks for a JSON list,
 *      here the model writes an answer and the pages come from the annotations only
 */
final class OpenAiProvider implements SearchProvider {
    public const BASE_URL = 'https://api.openai.com/v1';

    private readonly string $key;

    public function __construct(
        private readonly HttpClient $http,
        #[SensitiveParameter] string $key,
        /** a model id of OpenAI that takes the web search tool, without the provider */
        private readonly string $model,
        private readonly string $baseUrl = self::BASE_URL,
    ) {
        $this->key = $key;
    }

    public function name(): string {
        return 'openai';
    }

    public function search(string $query, int $limit = 5, ?Cancellation $cancellation = null): SearchResult {
        $request = new Request(rtrim($this->baseUrl, '/') . '/responses', 'POST', json_encode([
            'model' => $this->model,
            'instructions' => Ask::SYSTEM,
            'input' => $query,
            'tools' => [['type' => 'web_search']],
            'max_output_tokens' => Ask::MAX_TOKENS,
            // nothing of the search is kept by OpenAI for a later turn: every search stands alone
            'store' => false,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $request->setHeader('authorization', 'Bearer ' . $this->key);
        $request->setHeader('content-type', 'application/json');
        $data = Json::request($this->http, $request, 'OpenAI', $cancellation, Ask::TIMEOUT);
        $answer = [];
        $hits = [];
        foreach (Json::rows($data, 'output') as $item) {
            if (($item['type'] ?? null) !== 'message') {
                continue;
            }
            foreach (Json::rows($item, 'content') as $chunk) {
                if (($chunk['type'] ?? null) !== 'output_text') {
                    continue;
                }
                $text = Json::str($chunk, 'text');
                if ($text !== '') {
                    $answer[] = $text;
                }
                foreach (Json::rows($chunk, 'annotations') as $annotation) {
                    $url = ($annotation['type'] ?? null) === 'url_citation' ? Json::str($annotation, 'url') : '';
                    if ($url !== '' && !isset($hits[$url]) && count($hits) < $limit) {
                        $hits[$url] = new SearchHit(Json::str($annotation, 'title'), $url, '', count($hits) + 1);
                    }
                }
            }
        }
        $text = trim(implode("\n\n", $answer));
        return new SearchResult($this->name(), array_values($hits), $text === '' ? null : $text, $this->usage($data));
    }

    /** @param array<array-key, mixed> $data */
    private function usage(array $data): ?SearchUsage {
        $usage = isset($data['usage']) && is_array($data['usage']) ? $data['usage'] : null;
        if ($usage === null) {
            return null;
        }
        $int = static fn(mixed $v): int => is_int($v) ? max(0, $v) : 0;
        return new SearchUsage($this->model, $int($usage['input_tokens'] ?? 0), $int($usage['output_tokens'] ?? 0));
    }
}
