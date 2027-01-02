<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Translation\Tests\Extractor;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\Extractor\PhpAstExtractor;
use Symfony\Component\Translation\Extractor\Visitor\ConstraintVisitor;
use Symfony\Component\Translation\Extractor\Visitor\TranslatableMessageVisitor;
use Symfony\Component\Translation\Extractor\Visitor\TransMethodVisitor;
use Symfony\Component\Translation\MessageCatalogue;

final class PhpAstExtractorTest extends TestCase
{
    public const OTHER_DOMAIN = 'not_messages';

    #[DataProvider('resourcesProvider')]
    public function testExtraction(iterable|string $resource)
    {
        $extractor = new PhpAstExtractor([
            new TransMethodVisitor(),
            new TranslatableMessageVisitor(),
            new ConstraintVisitor([
                'NotBlank',
                'Isbn',
                'Length',
            ], new TranslatableMessageVisitor()),
        ]);
        $extractor->setPrefix('prefix');
        $catalogue = new MessageCatalogue('en');

        $extractor->extract($resource, $catalogue);

        $expectedHeredoc = <<<EOF
            heredoc key with whitespace and escaped \$\n sequences
            EOF;
        $expectedNowdoc = <<<'EOF'
            nowdoc key with whitespace and nonescaped \$\n sequences
            EOF;
        $expectedCatalogue = [
            'messages' => [
                'translatable single-quoted key' => 'prefixtranslatable single-quoted key',
                'translatable double-quoted key' => 'prefixtranslatable double-quoted key',
                'translatable heredoc key' => 'prefixtranslatable heredoc key',
                'translatable nowdoc key' => 'prefixtranslatable nowdoc key',
                "translatable double-quoted key with whitespace and escaped \$\n\" sequences" => "prefixtranslatable double-quoted key with whitespace and escaped \$\n\" sequences",
                'translatable single-quoted key with whitespace and nonescaped \$\n\' sequences' => 'prefixtranslatable single-quoted key with whitespace and nonescaped \$\n\' sequences',
                'translatable single-quoted key with "quote mark at the end"' => 'prefixtranslatable single-quoted key with "quote mark at the end"',
                'translatable '.$expectedHeredoc => 'prefixtranslatable '.$expectedHeredoc,
                'translatable '.$expectedNowdoc => 'prefixtranslatable '.$expectedNowdoc,
                'translatable concatenated message with heredoc and nowdoc' => 'prefixtranslatable concatenated message with heredoc and nowdoc',
                'translatable default domain' => 'prefixtranslatable default domain',
                'translatable-fqn single-quoted key' => 'prefixtranslatable-fqn single-quoted key',
                'translatable-fqn double-quoted key' => 'prefixtranslatable-fqn double-quoted key',
                'translatable-fqn heredoc key' => 'prefixtranslatable-fqn heredoc key',
                'translatable-fqn nowdoc key' => 'prefixtranslatable-fqn nowdoc key',
                "translatable-fqn double-quoted key with whitespace and escaped \$\n\" sequences" => "prefixtranslatable-fqn double-quoted key with whitespace and escaped \$\n\" sequences",
                'translatable-fqn single-quoted key with whitespace and nonescaped \$\n\' sequences' => 'prefixtranslatable-fqn single-quoted key with whitespace and nonescaped \$\n\' sequences',
                'translatable-fqn single-quoted key with "quote mark at the end"' => 'prefixtranslatable-fqn single-quoted key with "quote mark at the end"',
                'translatable-fqn '.$expectedHeredoc => 'prefixtranslatable-fqn '.$expectedHeredoc,
                'translatable-fqn '.$expectedNowdoc => 'prefixtranslatable-fqn '.$expectedNowdoc,
                'translatable-fqn concatenated message with heredoc and nowdoc' => 'prefixtranslatable-fqn concatenated message with heredoc and nowdoc',
                'translatable-fqn default domain' => 'prefixtranslatable-fqn default domain',
                'translatable-short single-quoted key' => 'prefixtranslatable-short single-quoted key',
                'translatable-short double-quoted key' => 'prefixtranslatable-short double-quoted key',
                'translatable-short heredoc key' => 'prefixtranslatable-short heredoc key',
                'translatable-short nowdoc key' => 'prefixtranslatable-short nowdoc key',
                "translatable-short double-quoted key with whitespace and escaped \$\n\" sequences" => "prefixtranslatable-short double-quoted key with whitespace and escaped \$\n\" sequences",
                'translatable-short single-quoted key with whitespace and nonescaped \$\n\' sequences' => 'prefixtranslatable-short single-quoted key with whitespace and nonescaped \$\n\' sequences',
                'translatable-short single-quoted key with "quote mark at the end"' => 'prefixtranslatable-short single-quoted key with "quote mark at the end"',
                'translatable-short '.$expectedHeredoc => 'prefixtranslatable-short '.$expectedHeredoc,
                'translatable-short '.$expectedNowdoc => 'prefixtranslatable-short '.$expectedNowdoc,
                'translatable-short concatenated message with heredoc and nowdoc' => 'prefixtranslatable-short concatenated message with heredoc and nowdoc',
                'translatable-short default domain' => 'prefixtranslatable-short default domain',
                'translatable-short named-argument' => 'prefixtranslatable-short named-argument',
                'translatable-short-fqn single-quoted key' => 'prefixtranslatable-short-fqn single-quoted key',
                'translatable-short-fqn double-quoted key' => 'prefixtranslatable-short-fqn double-quoted key',
                'translatable-short-fqn heredoc key' => 'prefixtranslatable-short-fqn heredoc key',
                'translatable-short-fqn nowdoc key' => 'prefixtranslatable-short-fqn nowdoc key',
                "translatable-short-fqn double-quoted key with whitespace and escaped \$\n\" sequences" => "prefixtranslatable-short-fqn double-quoted key with whitespace and escaped \$\n\" sequences",
                'translatable-short-fqn single-quoted key with whitespace and nonescaped \$\n\' sequences' => 'prefixtranslatable-short-fqn single-quoted key with whitespace and nonescaped \$\n\' sequences',
                'translatable-short-fqn single-quoted key with "quote mark at the end"' => 'prefixtranslatable-short-fqn single-quoted key with "quote mark at the end"',
                'translatable-short-fqn '.$expectedHeredoc => 'prefixtranslatable-short-fqn '.$expectedHeredoc,
                'translatable-short-fqn '.$expectedNowdoc => 'prefixtranslatable-short-fqn '.$expectedNowdoc,
                'translatable-short-fqn concatenated message with heredoc and nowdoc' => 'prefixtranslatable-short-fqn concatenated message with heredoc and nowdoc',
                'translatable-short-fqn default domain' => 'prefixtranslatable-short-fqn default domain',
                'single-quoted key' => 'prefixsingle-quoted key',
                'double-quoted key' => 'prefixdouble-quoted key',
                'heredoc key' => 'prefixheredoc key',
                'nowdoc key' => 'prefixnowdoc key',
                "double-quoted key with whitespace and escaped \$\n\" sequences" => "prefixdouble-quoted key with whitespace and escaped \$\n\" sequences",
                'single-quoted key with whitespace and nonescaped \$\n\' sequences' => 'prefixsingle-quoted key with whitespace and nonescaped \$\n\' sequences',
                'single-quoted key with "quote mark at the end"' => 'prefixsingle-quoted key with "quote mark at the end"',
                $expectedHeredoc => 'prefix'.$expectedHeredoc,
                $expectedNowdoc => 'prefix'.$expectedNowdoc,
                'concatenated message with heredoc and nowdoc' => 'prefixconcatenated message with heredoc and nowdoc',
                'default domain' => 'prefixdefault domain',
                '0' => 'prefix0',
                'nullsafe-method-call' => 'prefixnullsafe-method-call',
                'mix-named-arguments' => 'prefixmix-named-arguments',
                'mix-named-arguments-locale' => 'prefixmix-named-arguments-locale',
                'mix-named-arguments-without-domain' => 'prefixmix-named-arguments-without-domain',
                'ternary-if' => 'prefixternary-if',
                'ternary-else' => 'prefixternary-else',
                'ternary-concatenated-if' => 'prefixternary-concatenated-if',
                'ternary-concatenated-else' => 'prefixternary-concatenated-else',
                'nested-ternary-1' => 'prefixnested-ternary-1',
                'nested-ternary-2' => 'prefixnested-ternary-2',
                'nested-ternary-3' => 'prefixnested-ternary-3',
                'ternary-with-dynamic-else' => 'prefixternary-with-dynamic-else',
                'short-ternary-fallback' => 'prefixshort-ternary-fallback',
                'ternary-duplicate' => 'prefixternary-duplicate',
                'coalesce-fallback' => 'prefixcoalesce-fallback',
                'concat-dup' => 'prefixconcat-dup',
                'concat-dupp' => 'prefixconcat-dupp',
                'variable-assignation-concatenated' => 'prefixvariable-assignation-concatenated',
                'concat-du' => 'prefixconcat-du',
                'match-inline-draft' => 'prefixmatch-inline-draft',
                'match-inline-default' => 'prefixmatch-inline-default',
                'match-with-dynamic-arm' => 'prefixmatch-with-dynamic-arm',
                'match-variable-draft' => 'prefixmatch-variable-draft',
                'match-variable-published' => 'prefixmatch-variable-published',
                'variable-default' => 'prefixvariable-default',
                'variable-overridden' => 'prefixvariable-overridden',
                'variable-chained' => 'prefixvariable-chained',
                'variable-prefix-if' => 'prefixvariable-prefix-if',
                'variable-prefix-else' => 'prefixvariable-prefix-else',
                'variable-assigned-before-call' => 'prefixvariable-assigned-before-call',
                'variable-used-by-closure' => 'prefixvariable-used-by-closure',
                'variable-captured-by-arrow-function' => 'prefixvariable-captured-by-arrow-function',
                'compound-if' => 'prefixcompound-if',
                'compound-else' => 'prefixcompound-else',
                'compound-coalesce-fallback' => 'prefixcompound-coalesce-fallback',
                'self-referencing-if' => 'prefixself-referencing-if',
                'self-referencing-else' => 'prefixself-referencing-else',
                'interpolated-if' => 'prefixinterpolated-if',
                'interpolated-else' => 'prefixinterpolated-else',
                'interpolated-if-simple-syntax' => 'prefixinterpolated-if-simple-syntax',
                'interpolated-else-simple-syntax' => 'prefixinterpolated-else-simple-syntax',
                'interpolated-heredoc-if' => 'prefixinterpolated-heredoc-if',
                'interpolated-heredoc-else' => 'prefixinterpolated-heredoc-else',
                'switch-draft' => 'prefixswitch-draft',
                'switch-published' => 'prefixswitch-published',
                'switch-default' => 'prefixswitch-default',
                'variable-reused-first' => 'prefixvariable-reused-first',
                'variable-reused-second' => 'prefixvariable-reused-second',
                'ternary-with-empty-else' => 'prefixternary-with-empty-else',
            ],
            'not_messages' => [
                'translatable other-domain-test-no-params-short-array' => 'prefixtranslatable other-domain-test-no-params-short-array',
                'translatable other-domain-test-no-params-long-array' => 'prefixtranslatable other-domain-test-no-params-long-array',
                'translatable other-domain-test-params-short-array' => 'prefixtranslatable other-domain-test-params-short-array',
                'translatable other-domain-test-params-long-array' => 'prefixtranslatable other-domain-test-params-long-array',
                'translatable typecast' => 'prefixtranslatable typecast',
                'translatable-fqn other-domain-test-no-params-short-array' => 'prefixtranslatable-fqn other-domain-test-no-params-short-array',
                'translatable-fqn other-domain-test-no-params-long-array' => 'prefixtranslatable-fqn other-domain-test-no-params-long-array',
                'translatable-fqn other-domain-test-params-short-array' => 'prefixtranslatable-fqn other-domain-test-params-short-array',
                'translatable-fqn other-domain-test-params-long-array' => 'prefixtranslatable-fqn other-domain-test-params-long-array',
                'translatable-fqn typecast' => 'prefixtranslatable-fqn typecast',
                'translatable-short other-domain-test-no-params-short-array' => 'prefixtranslatable-short other-domain-test-no-params-short-array',
                'translatable-short other-domain-test-no-params-long-array' => 'prefixtranslatable-short other-domain-test-no-params-long-array',
                'translatable-short other-domain-test-params-short-array' => 'prefixtranslatable-short other-domain-test-params-short-array',
                'translatable-short other-domain-test-params-long-array' => 'prefixtranslatable-short other-domain-test-params-long-array',
                'translatable-short typecast' => 'prefixtranslatable-short typecast',
                'translatable-short disordered-named-arguments' => 'prefixtranslatable-short disordered-named-arguments',
                'translatable-short-fqn other-domain-test-no-params-short-array' => 'prefixtranslatable-short-fqn other-domain-test-no-params-short-array',
                'translatable-short-fqn other-domain-test-no-params-long-array' => 'prefixtranslatable-short-fqn other-domain-test-no-params-long-array',
                'translatable-short-fqn other-domain-test-params-short-array' => 'prefixtranslatable-short-fqn other-domain-test-params-short-array',
                'translatable-short-fqn other-domain-test-params-long-array' => 'prefixtranslatable-short-fqn other-domain-test-params-long-array',
                'translatable-short-fqn typecast' => 'prefixtranslatable-short-fqn typecast',
                'other-domain-test-no-params-short-array' => 'prefixother-domain-test-no-params-short-array',
                'other-domain-test-no-params-long-array' => 'prefixother-domain-test-no-params-long-array',
                'other-domain-test-params-short-array' => 'prefixother-domain-test-params-short-array',
                'other-domain-test-params-long-array' => 'prefixother-domain-test-params-long-array',
                'typecast' => 'prefixtypecast',
                'nullsafe-method-call-with-named-arguments' => 'prefixnullsafe-method-call-with-named-arguments',
                'ordered-named-arguments-in-trans-method' => 'prefixordered-named-arguments-in-trans-method',
                'disordered-named-arguments-in-trans-method' => 'prefixdisordered-named-arguments-in-trans-method',
                'variable-assignation-inlined-in-trans-method-call1' => 'prefixvariable-assignation-inlined-in-trans-method-call1',
                'variable-assignation-inlined-in-trans-method-call2' => 'prefixvariable-assignation-inlined-in-trans-method-call2',
                'variable-assignation-inlined-in-trans-method-call3' => 'prefixvariable-assignation-inlined-in-trans-method-call3',
                'variable-assignation-inlined-with-named-arguments-in-trans-method' => 'prefixvariable-assignation-inlined-with-named-arguments-in-trans-method',
                'mix-named-arguments-without-parameters' => 'prefixmix-named-arguments-without-parameters',
                'mix-named-arguments-disordered' => 'prefixmix-named-arguments-disordered',
                'const-domain' => 'prefixconst-domain',
                'ternary-other-domain-if' => 'prefixternary-other-domain-if',
                'ternary-other-domain-else' => 'prefixternary-other-domain-else',
                'variable-assignation-ternary-if' => 'prefixvariable-assignation-ternary-if',
                'variable-assignation-ternary-else' => 'prefixvariable-assignation-ternary-else',
            ],
            'ternary_domain_a' => [
                'ternary-domain-key' => 'prefixternary-domain-key',
            ],
            'ternary_domain_b' => [
                'ternary-domain-key' => 'prefixternary-domain-key',
            ],
            'variable_domain' => [
                'variable-domain-key' => 'prefixvariable-domain-key',
                'variable-named-domain-key' => 'prefixvariable-named-domain-key',
            ],
            'validators' => [
                'message-in-constraint-attribute' => 'prefixmessage-in-constraint-attribute',
                // 'custom Isbn message from attribute' => 'prefixcustom Isbn message from attribute',
                'custom Isbn message from attribute with options as array' => 'prefixcustom Isbn message from attribute with options as array',
                'custom Length exact message from attribute from named argument' => 'prefixcustom Length exact message from attribute from named argument',
                'custom Length exact message from attribute from named argument 1/2' => 'prefixcustom Length exact message from attribute from named argument 1/2',
                'custom Length min message from attribute from named argument 2/2' => 'prefixcustom Length min message from attribute from named argument 2/2',
                'custom Positive message from attribute' => 'prefixcustom Positive message from attribute',
                // 'custom Isbn message' => 'prefixcustom Isbn message',
                'custom Isbn message with options as array' => 'prefixcustom Isbn message with options as array',
                'custom Isbn message from named argument' => 'prefixcustom Isbn message from named argument',
                'custom Length exact message from named argument' => 'prefixcustom Length exact message from named argument',
                'custom Length exact message from named argument 1/2' => 'prefixcustom Length exact message from named argument 1/2',
                'custom Length min message from named argument 2/2' => 'prefixcustom Length min message from named argument 2/2',
                'custom Length min message with options as array' => 'prefixcustom Length min message with options as array',
                'custom Length max message with options as array' => 'prefixcustom Length max message with options as array',
            ],
        ];
        $actualCatalogue = $catalogue->all();

        $this->assertEquals($expectedCatalogue, $actualCatalogue);

        $filename = str_replace(\DIRECTORY_SEPARATOR, '/', __DIR__).'/../Fixtures/extractor-ast/translatable.html.php';
        $this->assertEquals(['sources' => [$filename.':2']], $catalogue->getMetadata('translatable single-quoted key'));
        $this->assertEquals(['sources' => [$filename.':37']], $catalogue->getMetadata('translatable other-domain-test-no-params-short-array', 'not_messages'));

        $filename = str_replace(\DIRECTORY_SEPARATOR, '/', __DIR__).'/../Fixtures/extractor-ast/translatable-fqn.html.php';
        $this->assertEquals(['sources' => [$filename.':2']], $catalogue->getMetadata('translatable-fqn single-quoted key'));
        $this->assertEquals(['sources' => [$filename.':37']], $catalogue->getMetadata('translatable-fqn other-domain-test-no-params-short-array', 'not_messages'));

        $filename = str_replace(\DIRECTORY_SEPARATOR, '/', __DIR__).'/../Fixtures/extractor-ast/translatable-short.html.php';
        $this->assertEquals(['sources' => [$filename.':2']], $catalogue->getMetadata('translatable-short single-quoted key'));
        $this->assertEquals(['sources' => [$filename.':37']], $catalogue->getMetadata('translatable-short other-domain-test-no-params-short-array', 'not_messages'));

        $filename = str_replace(\DIRECTORY_SEPARATOR, '/', __DIR__).'/../Fixtures/extractor-ast/translatable-short-fqn.html.php';
        $this->assertEquals(['sources' => [$filename.':2']], $catalogue->getMetadata('translatable-short-fqn single-quoted key'));
        $this->assertEquals(['sources' => [$filename.':37']], $catalogue->getMetadata('translatable-short-fqn other-domain-test-no-params-short-array', 'not_messages'));

        $filename = str_replace(\DIRECTORY_SEPARATOR, '/', __DIR__).'/../Fixtures/extractor-ast/translation.html.php';
        $this->assertEquals(['sources' => [$filename.':2']], $catalogue->getMetadata('single-quoted key'));
        $this->assertEquals(['sources' => [$filename.':37']], $catalogue->getMetadata('other-domain-test-no-params-short-array', 'not_messages'));
        $this->assertEquals(['sources' => [$filename.':79']], $catalogue->getMetadata('ternary-duplicate'));
        $this->assertEquals(['sources' => [$filename.':82']], $catalogue->getMetadata('concat-dup'));
        $this->assertEquals(['sources' => [$filename.':93']], $catalogue->getMetadata('match-variable-draft'));
        $this->assertEquals(['sources' => [$filename.':175']], $catalogue->getMetadata('variable-reused-first'));
    }

    public function testExtractionFromIndentedHeredocNowdoc()
    {
        $catalogue = new MessageCatalogue('en');

        $extractor = new PhpAstExtractor([
            new TransMethodVisitor(),
            new TranslatableMessageVisitor(),
            new ConstraintVisitor([
                'NotBlank',
                'Isbn',
                'Length',
            ], new TranslatableMessageVisitor()),
        ]);
        $extractor->setPrefix('prefix');
        $extractor->extract(__DIR__.'/../Fixtures/extractor-7.3/translation.html.php', $catalogue);

        $expectedCatalogue = [
            'messages' => [
                "heredoc\nindented\n  further" => "prefixheredoc\nindented\n  further",
                "nowdoc\nindented\n  further" => "prefixnowdoc\nindented\n  further",
            ],
        ];

        $this->assertEquals($expectedCatalogue, $catalogue->all());
    }

    public function testExtractionSkipsClassesNamedTranslatableMessageInOtherNamespaces()
    {
        $extractor = new PhpAstExtractor([new TranslatableMessageVisitor()]);
        $catalogue = new MessageCatalogue('en');

        $extractor->extract(__DIR__.'/../Fixtures/extractor-ast-other-namespace/', $catalogue);

        $this->assertSame(['message from the Symfony class' => 'message from the Symfony class'], $catalogue->all('messages'));
    }

    public function testExtractionOfVariablesLimitations()
    {
        $extractor = new PhpAstExtractor([new TransMethodVisitor()]);
        $catalogue = new MessageCatalogue('en');

        $extractor->extract(__DIR__.'/../Fixtures/extractor-ast-limitations/variables.php', $catalogue);

        $this->assertEquals([
            'messages' => [
                // values replaced by an assignment that always runs are not extracted, only the ones assigned in branches are kept
                // 'overwritten-value' => 'overwritten-value',
                'overwriting-value' => 'overwriting-value',
                // ".=" replaces the previous values, even when it is conditional
                // 'conditionally-suffixed' => 'conditionally-suffixed',
                'conditionally-suffixed-value' => 'conditionally-suffixed-value',
                // assignments made after the call are ignored, even when a loop runs the call again
                'loop-initial-value' => 'loop-initial-value',
                // 'loop-next-iteration-value' => 'loop-next-iteration-value',
                // assignments by reference are not tracked
                // 'referenced-value' => 'referenced-value',
                // 'closure-by-reference-value' => 'closure-by-reference-value',
                // array items are not resolved
                // 'array-item-draft' => 'array-item-draft',
                // 'array-item-published' => 'array-item-published',
                // 'foreach-item-first' => 'foreach-item-first',
                // 'foreach-item-second' => 'foreach-item-second',
                // 'destructured-value' => 'destructured-value',
                // 'constant-array-item' => 'constant-array-item',
                // static variables, parameter default values and property default values are not resolved
                // 'static-variable-value' => 'static-variable-value',
                // 'parameter-default-value' => 'parameter-default-value',
                // 'property-value' => 'property-value',
                // values returned by functions are not resolved, only the ones returned by methods
                // 'function-return-value' => 'function-return-value',
                // methods are found using reflection, so their class must be autoloadable
                // 'not-autoloadable-method-return-value' => 'not-autoloadable-method-return-value',
                // methods declared outside of the extracted paths (e.g. in vendor packages), or called on objects
                // of unknown class (like untyped parameters) are not resolved
                // 'method-return-variable-draft' => 'method-return-variable-draft',
            ],
        ], $catalogue->all());
    }

    public function testExtractionOfValuesReturnedByMethods()
    {
        $extractor = new PhpAstExtractor([new TransMethodVisitor()]);
        $catalogue = new MessageCatalogue('en');

        $extractor->extract(__DIR__.'/../Fixtures/ReturnedMessages/', $catalogue);

        $this->assertEquals([
            'messages' => [
                'method-return-enum-draft' => 'method-return-enum-draft',
                'method-return-enum-published' => 'method-return-enum-published',
                'method-return-switch-draft' => 'method-return-switch-draft',
                'method-return-switch-default' => 'method-return-switch-default',
                'method-return-variable-draft' => 'method-return-variable-draft',
                'method-return-variable-published' => 'method-return-variable-published',
                'method-return-recursive' => 'method-return-recursive',
            ],
        ], $catalogue->all());

        $filename = str_replace(\DIRECTORY_SEPARATOR, '/', __DIR__).'/../Fixtures/ReturnedMessages/article.html.php';
        // called on an enum case, a typed property, a declared return type and a typed parameter
        $this->assertEquals(['sources' => [$filename.':6', $filename.':9', $filename.':10', $filename.':18']], $catalogue->getMetadata('method-return-enum-draft'));
        // called on a variable, from another method of the class and on a static return type
        $this->assertEquals(['sources' => [$filename.':11', $filename.':12', $filename.':13']], $catalogue->getMetadata('method-return-variable-draft'));
    }

    public function testExtractionOfMessagesBuiltFromEnumCases()
    {
        $extractor = new PhpAstExtractor([new TransMethodVisitor()]);
        $catalogue = new MessageCatalogue('en');

        $extractor->extract(__DIR__.'/../Fixtures/EnumMessages/', $catalogue);

        $this->assertEqualsCanonicalizing([
            'status.pending',
            'status.paid',
            'Small',
            'Large',
            'variable.pending',
            'variable.paid',
            'property.Small',
            'property.Large',
            'case.paid',
            'status_description.pending',
            'status_description.paid',
            'country.xk',
            'country.other',
            'country_group.home',
            'country_group.xk.Small',
            'country_group.other.Small',
            'country_dynamic.Small',
            'country_dynamic.Large',
            'country_default.Large',
            'country_size.Small',
            'country_size.Large',
        ], array_keys($catalogue->all('messages')));
    }

    #[DataProvider('provideAliasedHelperResources')]
    public function testExtractionOfAliasedTranslationHelper(string|array $resource)
    {
        $extractor = new PhpAstExtractor([new TransMethodVisitor()]);
        $catalogue = new MessageCatalogue('en');

        $extractor->extract($resource, $catalogue);

        $this->assertSame(['checkout.total' => 'checkout.total'], $catalogue->all('messages'));
    }

    public static function provideAliasedHelperResources(): iterable
    {
        $file = __DIR__.'/../Fixtures/extractor-ast-aliased-helper/translation.php';

        yield 'file' => [$file];
        yield 'file list' => [[$file]];
        yield 'directory' => [\dirname($file)];
    }

    public function testExtractionSkipsFilesWithSyntaxErrors()
    {
        $extractor = new PhpAstExtractor([new TransMethodVisitor()]);
        $catalogue = new MessageCatalogue('en');

        $extractor->extract(__DIR__.'/../Fixtures/extractor-ast-syntax-error/', $catalogue);

        $this->assertSame(['message from a valid file' => 'message from a valid file'], $catalogue->all('messages'));
    }

    public static function resourcesProvider(): array
    {
        $directory = __DIR__.'/../Fixtures/extractor-ast/';
        $phpFiles = [];
        $splFiles = [];
        foreach (new \DirectoryIterator($directory) as $fileInfo) {
            if ($fileInfo->isDot()) {
                continue;
            }
            if (\in_array($fileInfo->getBasename(), ['translatable.html.php', 'translatable-fqn.html.php', 'translatable-short.html.php', 'translatable-short-fqn.html.php', 'translation.html.php', 'validator-constraints.php'], true)) {
                $phpFiles[] = $fileInfo->getPathname();
            }
            $splFiles[] = $fileInfo->getFileInfo();
        }

        return [
            [$directory],
            [$phpFiles],
            [glob($directory.'*')],
            [$splFiles],
            [new \ArrayObject(glob($directory.'*'))],
            [new \ArrayObject($splFiles)],
        ];
    }
}
