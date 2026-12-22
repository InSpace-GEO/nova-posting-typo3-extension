<?php

declare(strict_types=1);

namespace InSpace\NovaPublishing\Delivery;

use DOMElement;
use DOMNode;
use DOMXPath;
use TYPO3\HtmlSanitizer\Context;
use TYPO3\HtmlSanitizer\Visitor\VisitorInterface;

/**
 * Runs before the sanitizer's own visitor: rebuilds any element that carries prefixed attributes
 * (x:onclick, xlink:href) or namespace declarations (xmlns:x) as a plain element with only its
 * unprefixed attributes. The sanitizer's attribute allowlist compares local names, so it would
 * otherwise keep "x:onclick" (and remove a valid "href" next to an invalid "xlink:href").
 */
final class PlainAttributesVisitor implements VisitorInterface
{
    public function beforeTraverse(Context $context): void {}

    public function enterNode(DOMNode $domNode): ?DOMNode
    {
        if (!$domNode instanceof DOMElement || $domNode->ownerDocument === null || !self::hasNamespaces($domNode)) {
            return $domNode;
        }
        $plain = $domNode->ownerDocument->createElement($domNode->localName ?? $domNode->nodeName);
        foreach ($domNode->attributes as $attribute) {
            if ($attribute->namespaceURI === null && !str_contains($attribute->nodeName, ':')) {
                $plain->setAttribute($attribute->nodeName, $attribute->value);
            }
        }
        while ($domNode->firstChild !== null) {
            $plain->appendChild($domNode->firstChild);
        }
        return $plain;
    }

    public function leaveNode(DOMNode $domNode): ?DOMNode
    {
        return $domNode;
    }

    public function afterTraverse(Context $context): void {}

    private static function hasNamespaces(DOMElement $element): bool
    {
        foreach ($element->attributes as $attribute) {
            if ($attribute->namespaceURI !== null || str_contains($attribute->nodeName, ':')) {
                return true;
            }
        }
        foreach ((new DOMXPath($element->ownerDocument))->query('namespace::*', $element) ?: [] as $namespace) {
            if ($namespace->nodeName !== 'xmlns:xml') {
                return true;
            }
        }
        return false;
    }
}
