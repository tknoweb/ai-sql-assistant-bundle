<?php

namespace Tknoweb\AiSqlAssistantBundle\Tests\Unit\Twig;

use PHPUnit\Framework\TestCase;
use Tknoweb\AiSqlAssistantBundle\Twig\MarkdownExtension;

/**
 * The Markdown of the texts of the model, which a web page it read may have led to write anything: its HTML is escaped, its unsafe links dropped, its links opened in a new tab.
 */
class MarkdownExtensionTest extends TestCase
{
    public function testRendersTheMarkdownOfTheModel(): void
    {
        $html = (new MarkdownExtension())->toHtml("## Doors\n\n- **Automatic**: opens by itself\n- *Motorized*: opens on command\n\n| Kind | Control |\n| --- | --- |\n| Door | Yearly |");

        $this->assertStringContainsString('<h2>Doors</h2>', $html);
        $this->assertStringContainsString('<li><strong>Automatic</strong>: opens by itself</li>', $html);
        $this->assertStringContainsString('<em>Motorized</em>', $html);
        $this->assertStringContainsString('<table>', $html);
        $this->assertStringContainsString('<td>Yearly</td>', $html);
    }

    public function testEscapesTheHtmlAndDropsTheUnsafeLinks(): void
    {
        $html = (new MarkdownExtension())->toHtml("<script>alert(1)</script>\n\n<img src=x onerror=alert(1)>\n\n[click](javascript:alert(1)) [data](data:text/html,x)");

        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);
        $this->assertStringNotContainsString('javascript:', $html);
        $this->assertStringNotContainsString('href="data:', $html);
    }

    public function testOpensEveryLinkInANewTabWithoutReferrer(): void
    {
        $html = (new MarkdownExtension())->toHtml('See [the order](https://www.legifrance.gouv.fr/a).');

        $this->assertMatchesRegularExpression('~<a [^>]*href="https://www\.legifrance\.gouv\.fr/a"~', $html);
        $this->assertStringContainsString('target="_blank"', $html);
        $this->assertMatchesRegularExpression('~rel="[^"]*noopener[^"]*"~', $html);
        $this->assertMatchesRegularExpression('~rel="[^"]*noreferrer[^"]*"~', $html);
    }

    public function testRendersNothingForAnEmptyText(): void
    {
        $this->assertSame('', trim((new MarkdownExtension())->toHtml(null)));
    }
}
