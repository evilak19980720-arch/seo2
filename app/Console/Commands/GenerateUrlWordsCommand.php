<?php

namespace App\Console\Commands;

use App\Services\Ai\AiManager;
use App\Services\Sites\UrlWords;
use Illuminate\Console\Command;

/** Fills the spare URL words (slugs) of the main languages ahead of time; new languages also fill on first use. */
class GenerateUrlWordsCommand extends Command
{
    public const MAIN_LANGUAGES = ['en', 'pt', 'es', 'vi', 'id', 'th', 'fil', 'ms', 'fr', 'de', 'it', 'nl', 'pl', 'tr', 'ru', 'ja', 'ko', 'ar', 'hi', 'bn'];

    protected $signature = 'url-words:generate {languages?* : language codes, default: the main languages}';

    protected $description = '为各语言生成备用 URL 词（每个页面默认 30 个 slug），新站从中挑选别的站用得最少的词';

    public function handle(AiManager $ai): int
    {
        $languages = $this->argument('languages') ?: self::MAIN_LANGUAGES;
        foreach ($languages as $lang) {
            $note = UrlWords::ensure((string) $lang, $ai);
            $this->line($note ?? "URL 词库（{$lang}）：已经够用");
        }

        return self::SUCCESS;
    }
}
