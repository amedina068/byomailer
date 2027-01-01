<?php

namespace App\Mcp\Concerns;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;

trait DescribesMarkdownContent
{
    protected function markdownContentSchema(JsonSchema $schema): Type
    {
        return $schema->string()
            ->description('Body of the email as GitHub-flavored Markdown. Use it in place of html_content, not with it. The server converts it to HTML with the default styles of the dashboard editor and stores the HTML. You do not write inline styles. Raw HTML in the Markdown stays. {{ variable }} placeholders stay as they are, also in links: [Unsubscribe]({{ unsubscribe_url }}). Plain-text is derived automatically.');
    }
}
