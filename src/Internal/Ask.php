<?php

declare(strict_types=1);

namespace Mercurius\Search\Internal;

/**
 * @internal what a model that searches the web is asked to do, the same for every provider of such models
 */
final class Ask {
    public const SYSTEM = 'Ты помощник поиска. Ответь на запрос кратко и по существу по найденным страницам, со ссылками на источники. Если ответа нет — так и скажи.';
    /** the length of the answer: enough for a summary with links */
    public const MAX_TOKENS = 1500;
    /** a model searches and writes: slower than an index */
    public const TIMEOUT = 80.0;
}
