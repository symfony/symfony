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

use Symfony\Component\CssSelector\XPath\XPathExpr;

/**
 * XPath expression translator combination extension.
 *
 * This component is a port of the Python cssselect library,
 * which is copyright Ian Bicking, @see https://github.com/scrapy/cssselect.
 *
 * @author Franck Ranaivo-Harisoa <franckranaivo@gmail.com>
 *
 * @internal
 */
class RelationExtension extends AbstractExtension
{
    public function getRelativeCombinationTranslators(): array
    {
        return [
            ' ' => $this->translateRelationDescendant(...),
            '>' => $this->translateRelationChild(...),
            '+' => $this->translateRelationDirectAdjacent(...),
            '~' => $this->translateRelationIndirectAdjacent(...),
        ];
    }

    public function translateRelationDescendant(XPathExpr $xpath, XPathExpr $combinedXpath): XPathExpr
    {
        return $xpath->join('descendant-or-self::*/', $combinedXpath);
    }

    public function translateRelationChild(XPathExpr $xpath, XPathExpr $combinedXpath): XPathExpr
    {
        return $xpath->join('./', $combinedXpath);
    }

    public function translateRelationDirectAdjacent(XPathExpr $xpath, XPathExpr $combinedXpath): XPathExpr
    {
        $combinedXpath = $this->positionsToSiblings($combinedXpath);

        // position() and last() are evaluated on the following-sibling step, keep it
        if (preg_match('/\b(?:position|last)\(\)/', $combinedXpath->getCondition())) {
            return $xpath
                ->join('following-sibling::', $combinedXpath)
                ->addNameTest()
                ->addCondition('position() = 1');
        }

        // libxml stops at the first sibling only when [1] is the last predicate of the step
        return $xpath->join('following-sibling::*[1]/self::', $combinedXpath);
    }

    public function translateRelationIndirectAdjacent(XPathExpr $xpath, XPathExpr $combinedXpath): XPathExpr
    {
        return $xpath->join('following-sibling::', $this->positionsToSiblings($combinedXpath));
    }

    public function getName(): string
    {
        return 'relation';
    }

    /**
     * Replaces position() and last() by tests on the siblings.
     *
     * On the following-sibling axis, position() and last() don't count the preceding siblings.
     */
    private function positionsToSiblings(XPathExpr $xpath): XPathExpr
    {
        if (!str_starts_with($xpath, '*/')) {
            return $xpath;
        }

        return new XPathExpr('', $xpath->getElement(), XPathExpr::positionsToSiblings($xpath->getCondition(), $xpath->getElement()));
    }
}
