<?php

namespace Tknoweb\AiSqlAssistantBundle\Twig;

use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\ExternalLink\ExternalLinkExtension;
use League\CommonMark\Extension\GithubFlavoredMarkdownExtension;
use League\CommonMark\MarkdownConverter;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;

/**
 * Markdown of the texts of the model (lists, tables, bold...) turned into HTML for the chat. The model may be led by what it reads (a web page) to write anything: any HTML it writes is
 * escaped, a link with an unsafe scheme (javascript:...) is dropped, and every link opens in a new tab, without telling the page it leads to where it comes from.
 */
class MarkdownExtension extends AbstractExtension
{
    private ?MarkdownConverter $converter = null;

    public function getFilters(): array
    {
        return [
            new TwigFilter('ai_sql_assistant_markdown', $this->toHtml(...), ['is_safe' => ['html']]),
        ];
    }

    public function toHtml(?string $markdown): string
    {
        return (string) $this->getConverter()->convert((string) $markdown);
    }

    private function getConverter(): MarkdownConverter
    {
        if (null === $this->converter) {
            $environment = new Environment([
                'html_input' => 'escape',
                'allow_unsafe_links' => false,
                'max_nesting_level' => 20,
                'external_link' => [
                    // Every host is external, so that every link gets the attributes below
                    'internal_hosts' => [],
                    'open_in_new_window' => true,
                    'noopener' => 'external',
                    'noreferrer' => 'external',
                ],
            ]);
            $environment->addExtension(new CommonMarkCoreExtension());
            $environment->addExtension(new GithubFlavoredMarkdownExtension());
            $environment->addExtension(new ExternalLinkExtension());
            $this->converter = new MarkdownConverter($environment);
        }

        return $this->converter;
    }
}
