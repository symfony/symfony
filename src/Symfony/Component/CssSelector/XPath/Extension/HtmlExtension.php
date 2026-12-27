<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\CssSelector\XPath\Extension;

use Symfony\Component\CssSelector\Exception\ExpressionErrorException;
use Symfony\Component\CssSelector\Node\FunctionNode;
use Symfony\Component\CssSelector\XPath\Translator;
use Symfony\Component\CssSelector\XPath\XPathExpr;

/**
 * XPath expression translator HTML extension.
 *
 * This component is a port of the Python cssselect library,
 * which is copyright Ian Bicking, @see https://github.com/SimonSapin/cssselect.
 *
 * @author Jean-François Simon <jeanfrancois.simon@sensiolabs.com>
 *
 * @internal
 */
class HtmlExtension extends AbstractExtension
{
    private const INPUT_TYPE = "translate(@type, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz')";
    private const NON_HIDDEN_INPUT = "(name(.) = 'input' and not(".self::INPUT_TYPE." = 'hidden'))";

    // The required attribute doesn't apply to these types of input.
    private const REQUIRABLE = "((name(.) = 'input' and not(contains('|hidden|range|color|submit|image|reset|button|', concat('|', ".self::INPUT_TYPE.", '|')))) or name(.) = 'select' or name(.) = 'textarea')";

    // Each disabled fieldset ancestor disables the element, except the one whose first legend
    // child the element sits in. Those excepted fieldsets are exactly the parents of the
    // ancestors-or-self that are a first legend child of a disabled fieldset, one for one, so
    // the element is disabled as soon as the first count exceeds the second one. Counting keeps
    // this to two cheap ancestor walks instead of a predicate run on every ancestor.
    private const DISABLING_FIELDSET = 'count(ancestor::fieldset[@disabled]) > count(ancestor-or-self::legend[not(preceding-sibling::legend)][parent::fieldset[@disabled]])';

    public function __construct(Translator $translator)
    {
        $translator
            ->getExtension('node')
            ->setFlag(NodeExtension::ELEMENT_NAME_IN_LOWER_CASE, true)
            ->setFlag(NodeExtension::ATTRIBUTE_NAME_IN_LOWER_CASE, true);
    }

    public function getPseudoClassTranslators(): array
    {
        return [
            'checked' => $this->translateChecked(...),
            'link' => $this->translateLink(...),
            'any-link' => $this->translateAnyLink(...),
            'disabled' => $this->translateDisabled(...),
            'enabled' => $this->translateEnabled(...),
            'required' => $this->translateRequired(...),
            'optional' => $this->translateOptional(...),
            'selected' => $this->translateSelected(...),
            'invalid' => $this->translateInvalid(...),
            'hover' => $this->translateHover(...),
            'visited' => $this->translateVisited(...),
        ];
    }

    public function getFunctionTranslators(): array
    {
        return [
            'lang' => $this->translateLang(...),
        ];
    }

    public function translateChecked(XPathExpr $xpath): XPathExpr
    {
        $type = self::INPUT_TYPE;

        return $xpath->addCondition(
            "(@selected and name(.) = 'option') or "
            .'(@checked '
            ."and (name(.) = 'input' or name(.) = 'command')"
            ."and ($type = 'checkbox' or $type = 'radio'))"
        );
    }

    public function translateLink(XPathExpr $xpath): XPathExpr
    {
        return $xpath->addCondition("@href and (name(.) = 'a' or name(.) = 'link' or name(.) = 'area')");
    }

    public function translateAnyLink(XPathExpr $xpath): XPathExpr
    {
        return $xpath->addCondition("@href and (name(.) = 'a' or name(.) = 'area')");
    }

    public function translateDisabled(XPathExpr $xpath): XPathExpr
    {
        return $xpath->addCondition(
            '('
                .'@disabled and'
                .'('
                    .self::NON_HIDDEN_INPUT
                    ." or name(.) = 'button'"
                    ." or name(.) = 'select'"
                    ." or name(.) = 'textarea'"
                    ." or name(.) = 'command'"
                    ." or name(.) = 'fieldset'"
                    ." or name(.) = 'optgroup'"
                    ." or name(.) = 'option'"
                .')'
            .') or ('
                .self::NON_HIDDEN_INPUT
                ." or name(.) = 'button'"
                ." or name(.) = 'select'"
                ." or name(.) = 'textarea'"
                ." or name(.) = 'fieldset'"
            .')'
            .' and '.self::DISABLING_FIELDSET
            ." or (name(.) = 'option' and ancestor::optgroup[@disabled])"
        );
    }

    public function translateEnabled(XPathExpr $xpath): XPathExpr
    {
        return $xpath->addCondition(
            '('
                .'@href and ('
                    ."name(.) = 'a'"
                    ." or name(.) = 'link'"
                    ." or name(.) = 'area'"
                .')'
            .') or ('
                .'('
                    ."name(.) = 'command'"
                    ." or name(.) = 'optgroup'"
                .')'
                .' and not(@disabled)'
            .') or ('
                .'('
                    .self::NON_HIDDEN_INPUT
                    ." or name(.) = 'button'"
                    ." or name(.) = 'select'"
                    ." or name(.) = 'textarea'"
                    ." or name(.) = 'keygen'"
                    ." or name(.) = 'fieldset'"
                .')'
                .' and not(@disabled or '.self::DISABLING_FIELDSET.')'
            .') or ('
                ."name(.) = 'option' and not("
                    .'@disabled or ancestor::optgroup[@disabled]'
                .')'
            .')'
        );
    }

    public function translateRequired(XPathExpr $xpath): XPathExpr
    {
        return $xpath->addCondition('@required and '.self::REQUIRABLE);
    }

    public function translateOptional(XPathExpr $xpath): XPathExpr
    {
        return $xpath->addCondition('not(@required) and '.self::REQUIRABLE);
    }

    /**
     * @throws ExpressionErrorException
     */
    public function translateLang(XPathExpr $xpath, FunctionNode $function): XPathExpr
    {
        $arguments = $function->getArguments();
        if (1 !== \count($arguments) || !($arguments[0]->isString() || $arguments[0]->isIdentifier())) {
            throw new ExpressionErrorException('Expected a single string or identifier for :lang(), got '.implode(', ', $arguments));
        }

        return $xpath->addCondition(\sprintf(
            'ancestor-or-self::*[@lang][1][starts-with(concat('
            ."translate(@%s, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz'), '-')"
            .', %s)]',
            'lang',
            Translator::getXpathLiteral(strtolower($arguments[0]->getValue()).'-')
        ));
    }

    public function translateSelected(XPathExpr $xpath): XPathExpr
    {
        return $xpath->addCondition("(@selected and name(.) = 'option')");
    }

    public function translateInvalid(XPathExpr $xpath): XPathExpr
    {
        return $xpath->addCondition('0');
    }

    public function translateHover(XPathExpr $xpath): XPathExpr
    {
        return $xpath->addCondition('0');
    }

    public function translateVisited(XPathExpr $xpath): XPathExpr
    {
        return $xpath->addCondition('0');
    }

    public function getName(): string
    {
        return 'html';
    }
}
