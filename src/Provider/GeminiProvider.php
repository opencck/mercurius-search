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
 * Search through a Gemini model by a key of the Gemini API with its Google Search tool: an answer and the pages it
 * leaned on (grounding chunks). The links of the pages are redirects of Google that lead to the page; the title is the
 * site. Costs a model call and the grounding on top of it.
 */
final class GeminiProvider implements SearchProvider {
    public const BASE_URL = 'https://generativelanguage.googleapis.com/v1beta';

    private readonly string $key;

    public function __construct(
        private readonly HttpClient $http,
        #[SensitiveParameter] string $key,
        /** a model id of the Gemini API, without the provider */
        private readonly string $model,
        private readonly string $baseUrl = self::BASE_URL,
    ) {
        $this->key = $key;
    }

    public function name(): string {
        return 'gemini';
    }

    public function search(string $query, int $limit = 5, ?Cancellation $cancellation = null): SearchResult {
        $request = new Request(rtrim($this->baseUrl, '/') . '/models/' . rawurlencode($this->model) . ':generateContent', 'POST', json_encode([
            'systemInstruction' => ['parts' => [['text' => Ask::SYSTEM]]],
            'contents' => [['role' => 'user', 'parts' => [['text' => $query]]]],
            'tools' => [['google_search' => new \stdClass()]],
            'generationConfig' => ['maxOutputTokens' => Ask::MAX_TOKENS],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        // the key goes in a header: an address is written to logs
        $request->setHeader('x-goog-api-key', $this->key);
        $request->setHeader('content-type', 'application/json');
        $data = Json::request($this->http, $request, 'Gemini', $cancellation, Ask::TIMEOUT);
        $candidate = Json::rows($data, 'candidates')[0] ?? [];
        $content = isset($candidate['content']) && is_array($candidate['content']) ? $candidate['content'] : [];
        $answer = '';
        foreach (Json::rows($content, 'parts') as $part) {
            // a thought of the model is not the answer
            if (($part['thought'] ?? false) !== true && isset($part['text']) && is_string($part['text'])) {
                $answer .= $part['text'];
            }
        }
        $hits = [];
        $grounding = isset($candidate['groundingMetadata']) && is_array($candidate['groundingMetadata']) ? $candidate['groundingMetadata'] : [];
        foreach (Json::rows($grounding, 'groundingChunks') as $chunk) {
            $web = isset($chunk['web']) && is_array($chunk['web']) ? $chunk['web'] : [];
            $url = Json::str($web, 'uri');
            if (str_starts_with($url, 'https://') && !isset($hits[$url]) && count($hits) < $limit) {
                $hits[$url] = new SearchHit(Json::str($web, 'title'), $url, '', count($hits) + 1);
            }
        }
        $answer = trim($answer);
        return new SearchResult($this->name(), array_values($hits), $answer === '' ? null : $answer, $this->usage($data));
    }

    /** @param array<array-key, mixed> $data */
    private function usage(array $data): ?SearchUsage {
        $usage = isset($data['usageMetadata']) && is_array($data['usageMetadata']) ? $data['usageMetadata'] : null;
        if ($usage === null) {
            return null;
        }
        $int = static fn(mixed $v): int => is_int($v) ? max(0, $v) : 0;
        // what the search tool put into the prompt is paid as input, the thoughts as output
        return new SearchUsage(
            $this->model,
            $int($usage['promptTokenCount'] ?? 0) + $int($usage['toolUsePromptTokenCount'] ?? 0),
            $int($usage['candidatesTokenCount'] ?? 0) + $int($usage['thoughtsTokenCount'] ?? 0),
        );
    }
}
