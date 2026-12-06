<?php

declare(strict_types=1);

namespace RepinsPL\PhpCsFixerHtmlIndent\Tests\Functional;

use PHPUnit\Framework\Attributes\DataProvider;
use RepinsPL\PhpCsFixerHtmlIndent\Tests\AbstractFixerTestCase;

final class BlockLayoutMatrixTest extends AbstractFixerTestCase
{
    #[DataProvider('provideLayouts')]
    public function testEveryLayoutIsLeftUnchanged(string $input): void
    {
        // The general property the fixer pair owes: a file that is already
        // correctly indented comes out of the formatter unchanged, whatever the
        // shape of its PHP islands. The matrix below crosses every earlier-block
        // scope (one left open across the island, one closed before the later
        // block, none at all) with both separators (the two blocks adjacent, or
        // a line of HTML between them) and eight shapes of the later block.
        //
        // What breaks without that property is always a block the dedent fixer
        // deliberately leaves alone: one with no HTML base indent, one whose
        // close tag is reached only by leaving the scope its open tag lives in,
        // or one whose braces are still unbalanced at its own close tag. Once an
        // earlier block has been dedented to column 0, statement_indentation
        // re-indents those blocks too, and the pair used to have no way of
        // putting them back -- so some grew by a level (or several) on every
        // run, and others dropped a line to column 0 and stayed there.
        $result = $this->runPhpCsFixer($input, [
            'RepinsPL/html_context_dedent' => true,
            'RepinsPL/html_context_reindent' => true,
            'statement_indentation' => true,
        ], "\t");

        self::assertSame($input, $result);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideLayouts(): iterable
    {
        $earlier = [
            // An "if" opened in one island and closed in another, with the later
            // block sitting inside that still-open scope.
            'open scope' => [
                "<?php if (\$a) { ?>\n\t<!-- e -->\n\t<?php\n\t\$b = 1;\n\t?>\n",
                "<?php } ?>\n",
            ],
            // The same scope, but closed before the later block starts.
            'closed scope' => [
                "<?php if (\$a) { ?>\n\t<!-- e -->\n\t<?php\n\t\$b = 1;\n\t?>\n<?php } ?>\n<div>\n",
                "</div>\n",
            ],
            // No PHP scope at all, just an indented block inside HTML.
            'no scope' => [
                "<div>\n\t<?php\n\t\$b = 1;\n\t?>\n",
                "</div>\n",
            ],
        ];

        $separators = [
            // Nothing between the close tag and the next open tag: T_CLOSE_TAG
            // swallows the newline, so the T_INLINE_HTML in between is bare
            // indentation and the later block has no detectable base indent.
            'adjacent' => '',
            'html line' => "\t<!-- s -->\n",
        ];

        $close1Inline = "\t<?php } ?>\n";
        $close1Block = "\t<?php\n\t}\n\t?>\n";
        $close2Inline = "\t\t<?php } ?>\n\t<?php } ?>\n";
        $close2Block = "\t<?php\n\t\t}\n\t}\n\t?>\n";

        $later = [
            'comments' => "\t<?php\n\t// x\n\t// y\n\t?>\n",
            'statements' => "\t<?php\n\t\$c = 1;\n\t\$d = 2;\n\t?>\n",
            'one brace, inline close' => "\t<?php\n\tif (\$c) {\n\t\t?>\n\t\t<!-- l -->\n" . $close1Inline,
            'one brace, block close' => "\t<?php\n\tif (\$c) {\n\t\t?>\n\t\t<!-- l -->\n" . $close1Block,
            'statement then brace' => "\t<?php\n\t\$c = 1;\n\tif (\$d) {\n\t\t?>\n\t\t<!-- l -->\n" . $close1Inline,
            'comment then brace' => "\t<?php\n\t// x\n\tif (\$d) {\n\t\t?>\n\t\t<!-- l -->\n" . $close1Inline,
            'two braces, inline close' => "\t<?php\n\tif (\$c) {\n\t\tforeach (\$d as \$e) {\n\t\t\t?>\n\t\t\t<!-- l -->\n" . $close2Inline,
            'two braces, block close' => "\t<?php\n\tif (\$c) {\n\t\tforeach (\$d as \$e) {\n\t\t\t?>\n\t\t\t<!-- l -->\n" . $close2Block,
        ];

        foreach ($earlier as $earlierName => [$start, $end]) {
            foreach ($separators as $separatorName => $separator) {
                foreach ($later as $laterName => $block) {
                    yield sprintf('%s, %s, %s', $earlierName, $separatorName, $laterName) => [
                        $start . $separator . $block . $end,
                    ];
                }
            }
        }
    }
}
