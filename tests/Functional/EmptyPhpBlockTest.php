<?php

declare(strict_types=1);

namespace RepinsPL\PhpCsFixerHtmlIndent\Tests\Functional;

use RepinsPL\PhpCsFixerHtmlIndent\Tests\AbstractFixerTestCase;

final class EmptyPhpBlockTest extends AbstractFixerTestCase
{
    public function testEmptyBlockKeepsItsCloseTagIndent(): void
    {
        // A block with no body at all: dedent clears its only whitespace token
        // and the runner drops the emptied token, so by the time reindent runs the
        // close tag follows T_OPEN_TAG directly and the block spans no tokens.
        // reindentBlock() therefore found nothing to indent and the close tag was
        // left at column 0. No other rule is enabled here, so the pair must be a
        // no-op on its own.
        $input = <<<'PHP'
            <div>
            	<?php
            	?>
            </div>

            PHP;

        $result = $this->runPhpCsFixer($input, [
            'RepinsPL/html_context_dedent' => true,
            'RepinsPL/html_context_reindent' => true,
        ], "\t");

        self::assertSame($input, $result);
    }
}
