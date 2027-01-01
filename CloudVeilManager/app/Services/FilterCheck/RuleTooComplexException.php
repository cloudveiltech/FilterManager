<?php

namespace App\Services\FilterCheck;

use RuntimeException;

/**
 * A rule needed too much work to match against a URL (usually many wildcards),
 * so the check stopped instead of tying up the server. Also thrown when the
 * check as a whole has used up its work limit.
 */
class RuleTooComplexException extends RuntimeException
{
    public function __construct(
        public readonly AbpRule $rule,
        public readonly ?FilterCategory $category = null,
        public readonly bool $checkLimitReached = false,
    ) {
        $where = $rule->raw.($category ? " ({$category->category} list)" : '');

        parent::__construct($checkLimitReached
            ? "This check reached its work limit at the rule {$where}. Try checking fewer or shorter URLs."
            : "A rule is too complex to check: {$where}.");
    }

    public function inCategory(FilterCategory $category): self
    {
        return new self($this->rule, $category, $this->checkLimitReached);
    }
}
