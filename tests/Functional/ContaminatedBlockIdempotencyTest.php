<?php

declare(strict_types=1);

namespace RepinsPL\PhpCsFixerHtmlIndent\Tests\Functional;

use PHPUnit\Framework\Attributes\DataProvider;
use RepinsPL\PhpCsFixerHtmlIndent\Tests\AbstractFixerTestCase;

final class ContaminatedBlockIdempotencyTest extends AbstractFixerTestCase
{
    #[DataProvider('provideContaminatedBlocks')]
    public function testIndentDoesNotGrowOnRepeatedRuns(string $input, string $indent): void
    {
        // Dedenting a block to column 0 makes statement_indentation shift every
        // line of a *later* block in the same scope right by the enclosing
        // scope's indent — the block's first statement included. Reindent used to
        // add codeIndent on top of that shift instead of stripping it first, so
        // each run of the formatter added one more indentation level, without
        // bound. Every input below is already correctly indented (plain
        // statement_indentation leaves it alone), so the file must come out
        // unchanged; an unchanged result is also what makes the pair idempotent.
        $result = $this->runPhpCsFixer($input, [
            'RepinsPL/html_context_dedent' => true,
            'RepinsPL/html_context_reindent' => true,
            'statement_indentation' => true,
        ], $indent);

        self::assertSame($input, $result);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideContaminatedBlocks(): iterable
    {
        yield 'comment-only block, tabs' => [
            <<<'PHP'
            <?php if ($a) { ?>
            	<!-- x -->
            	<?php
            	$b = 1;
            	?>
            	<!-- y -->
            	<?php
            	// x
            	// y
            	?>
            <?php } ?>

            PHP,
            "\t",
        ];

        yield 'comment-only block, spaces' => [
            <<<'PHP'
            <?php if ($a) { ?>
                <!-- x -->
                <?php
                $b = 1;
                ?>
                <!-- y -->
                <?php
                // x
                // y
                ?>
            <?php } ?>

            PHP,
            '    ',
        ];

        yield 'block straight after a close tag, tabs' => [
            <<<'PHP'
            <?php if ($a) { ?>
            	<!-- x -->
            	<?php
            	$b = 1;
            	?>
            	<?php
            	if ($c) {
            		$d = 1;
            		?>
            		<!-- y -->
            	<?php } ?>
            <?php } ?>

            PHP,
            "\t",
        ];

        yield 'block straight after a close tag, spaces' => [
            <<<'PHP'
            <?php if ($a) { ?>
                <!-- x -->
                <?php
                $b = 1;
                ?>
                <?php
                if ($c) {
                    $d = 1;
                    ?>
                    <!-- y -->
                <?php } ?>
            <?php } ?>

            PHP,
            '    ',
        ];

        yield 'statements after an empty block, tabs' => [
            <<<'PHP'
            <?php if ($a) { ?>
            	<!-- x -->
            	<?php
            	?>
            	<!-- y -->
            	<?php
            	$c = 1;
            	$d = 2;
            	?>
            <?php } ?>

            PHP,
            "\t",
        ];
    }
}
