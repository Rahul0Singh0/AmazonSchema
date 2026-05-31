<?php

namespace App\Service;

/**
 * Validates a product attribute payload against JSON Schema allOf rules.
 * Produces arrays of required, missing, and forbidden fields.
 */
class SchemaValidatorService
{
    // ─── Public API ────────────────────────────────────────

    /**
     * Validate payload attributes against the allOf schema rules.
     *
     * @param  array $allOf    The raw allOf rules array
     * @param  array $payload  The product payload (with or without 'attributes' key)
     * @return array           Validation result
     */
    public function validate(array $allOf, array $payload): array
    {
        $attrs = $payload['attributes'] ?? $payload;

        $required     = [];
        $forbidden    = [];
        $constraints  = [];
        $matchedRules = [];

        foreach ($allOf as $rule) {
            $this->walkRule($rule, $attrs, $required, $forbidden, $constraints, $matchedRules);
        }

        $required    = array_values(array_unique($required));
        $forbidden   = array_values(array_unique($forbidden));
        $constraints = array_values(array_unique($constraints));

        $missing              = $this->findMissing($required, $attrs);
        $forbiddenViolations  = $this->findForbiddenViolations($forbidden, $attrs);

        return [
            'summary' => [
                'total_rules_evaluated' => count($allOf),
                'total_required_fields' => count($required),
                'missing_count'         => count($missing),
                'forbidden_violations'  => count($forbiddenViolations),
            ],
            'all_required_fields'        => $required,
            'missing_required_fields'    => $missing,
            'forbidden_field_violations' => $forbiddenViolations,
            'active_constraints'         => $constraints,
            'rule_trace'                 => $matchedRules,
        ];
    }

    // ─── Rule Walker ───────────────────────────────────────

    private function walkRule(
        array $rule,
        array $attrs,
        array &$required,
        array &$forbidden,
        array &$constraints,
        array &$matchedRules
    ): void {
        // Group: allOf wrapper with no if/then
        if (!isset($rule['if']) && !isset($rule['then']) && isset($rule['allOf'])) {
            foreach ($rule['allOf'] as $sub) {
                $this->walkRule($sub, $attrs, $required, $forbidden, $constraints, $matchedRules);
            }
            return;
        }

        // Properties-level rule (nested if/then inside property items)
        if (!isset($rule['if']) && !isset($rule['then']) && isset($rule['properties'])) {
            foreach ($rule['properties'] as $field => $propSchema) {
                if (isset($propSchema['items']['if'])) {
                    $this->walkRule(
                        $propSchema['items'],
                        $attrs,
                        $required,
                        $forbidden,
                        $constraints,
                        $matchedRules
                    );
                }
            }
            return;
        }

        $conditionMet = !isset($rule['if']) || $this->evalCondition($rule['if'], $attrs);

        if ($conditionMet) {
            if (isset($rule['then'])) {
                $condText = isset($rule['if']) ? $this->extractConditionText($rule['if']) : '(always)';
                $reqs = $this->collectRequirements($rule['then']);

                foreach ($reqs['required'] as $r) {
                    $required[]          = $r;
                    $matchedRules[$r][]  = "IF $condText → REQUIRE $r";
                }
                foreach ($reqs['forbidden'] as $f) {
                    $forbidden[]         = $f;
                    $matchedRules[$f][]  = "IF $condText → FORBID $f";
                }
                foreach ($reqs['constraints'] as $c) {
                    $constraints[] = $c;
                }
            }
        } else {
            if (isset($rule['else'])) {
                $this->walkElse($rule['else'], $attrs, $required, $forbidden, $constraints, $matchedRules);
            }
        }
    }

    private function walkElse(
        array $rule,
        array $attrs,
        array &$required,
        array &$forbidden,
        array &$constraints,
        array &$matchedRules
    ): void {
        $conditionMet = !isset($rule['if']) || $this->evalCondition($rule['if'], $attrs);

        if ($conditionMet) {
            if (isset($rule['then'])) {
                $condText = isset($rule['if']) ? $this->extractConditionText($rule['if']) : '(else branch)';
                $reqs = $this->collectRequirements($rule['then']);

                foreach ($reqs['required'] as $r) {
                    $required[]         = $r;
                    $matchedRules[$r][] = "ELSE IF $condText → REQUIRE $r";
                }
                foreach ($reqs['forbidden'] as $f) {
                    $forbidden[]        = $f;
                    $matchedRules[$f][] = "ELSE IF $condText → FORBID $f";
                }
                foreach ($reqs['constraints'] as $c) {
                    $constraints[] = $c;
                }
            }
        } else {
            if (isset($rule['else'])) {
                $this->walkElse($rule['else'], $attrs, $required, $forbidden, $constraints, $matchedRules);
            }
        }
    }

    // ─── Condition Evaluator ───────────────────────────────

    private function evalCondition(array $condition, array $attrs): bool
    {
        if (isset($condition['not'])) {
            return !$this->evalCondition($condition['not'], $attrs);
        }

        if (isset($condition['allOf'])) {
            foreach ($condition['allOf'] as $sub) {
                if (!$this->evalCondition($sub, $attrs)) return false;
            }
            return true;
        }

        if (isset($condition['anyOf'])) {
            foreach ($condition['anyOf'] as $sub) {
                if ($this->evalCondition($sub, $attrs)) return true;
            }
            return false;
        }

        if (isset($condition['properties'])) {
            if (isset($condition['required'])) {
                foreach ($condition['required'] as $field) {
                    if (!isset($attrs[$field])) return false;
                }
            }
            foreach ($condition['properties'] as $field => $schema) {
                if (!$this->fieldMatchesSchema($attrs[$field] ?? null, $schema)) return false;
            }
            return true;
        }

        if (isset($condition['required'])) {
            foreach ($condition['required'] as $field) {
                if (!isset($attrs[$field])) return false;
            }
            return true;
        }

        return true;
    }

    private function fieldMatchesSchema(mixed $fieldValue, array $schema): bool
    {
        if (!is_array($fieldValue)) return false;

        $inner = $schema;
        while (is_array($inner)) {
            if (isset($inner['contains'])) {
                $inner = $inner['contains'];
            } elseif (isset($inner['items'])) {
                $inner = $inner['items'];
            } else {
                break;
            }
        }

        foreach ($fieldValue as $item) {
            if (is_array($item) && $this->matchesInnerSchema($item, $inner)) return true;
        }

        return false;
    }

    private function matchesInnerSchema(array $item, array $inner): bool
    {
        if (isset($inner['required'])) {
            foreach ($inner['required'] as $req) {
                if (!array_key_exists($req, $item)) return false;
            }
        }

        if (isset($inner['properties'])) {
            foreach ($inner['properties'] as $subField => $subSchema) {
                $val = $item[$subField] ?? null;
                if (isset($subSchema['enum'])) {
                    if ($val === null) return false;
                    if (!in_array($val, $subSchema['enum'], true)) return false;
                }
            }
        }

        return true;
    }

    // ─── Requirement Collector ─────────────────────────────

    private function collectRequirements(array $then): array
    {
        $required    = [];
        $forbidden   = [];
        $constraints = [];

        if (isset($then['required'])) {
            foreach ($then['required'] as $f) $required[] = $f;
        }

        if (isset($then['not']['required'])) {
            foreach ($then['not']['required'] as $f) $forbidden[] = $f;
        }

        if (isset($then['properties'])) {
            foreach ($then['properties'] as $field => $schema) {
                if (!is_array($schema)) continue;
                $inner = $schema;
                while (is_array($inner) && isset($inner['items'])) $inner = $inner['items'];

                if (is_array($inner) && isset($inner['required'])) {
                    foreach ($inner['required'] as $sub) $required[] = "$field.$sub";
                }
                if (is_array($inner) && isset($inner['not']['required'])) {
                    foreach ($inner['not']['required'] as $sub) $forbidden[] = "$field.$sub";
                }
                if (is_array($inner) && isset($inner['properties'])) {
                    foreach ($inner['properties'] as $sub => $ss) {
                        $fqn = "$field.$sub";
                        if (is_array($ss) && isset($ss['enum'])) {
                            $vals = implode(', ', array_map(
                                fn($v) => json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                                $ss['enum']
                            ));
                            $constraints[] = "$fqn must be one of: [$vals]";
                        }
                        if (is_array($ss) && isset($ss['multipleOf'])) {
                            $constraints[] = "$fqn must be multiple of " . $ss['multipleOf'];
                        }
                        if (is_array($ss) && isset($ss['maxItems'])) {
                            $constraints[] = "$fqn maxItems=" . $ss['maxItems'];
                        }
                    }
                }
            }
        }

        return compact('required', 'forbidden', 'constraints');
    }

    // ─── Payload Checkers ──────────────────────────────────

    private function findMissing(array $required, array $attrs): array
    {
        $missing = [];
        foreach ($required as $field) {
            if (str_contains($field, '.')) {
                [$top, $sub] = explode('.', $field, 2);
                if (!isset($attrs[$top]) || !is_array($attrs[$top])) {
                    $missing[] = $field;
                } else {
                    foreach ($attrs[$top] as $item) {
                        if (is_array($item) && !array_key_exists($sub, $item)) {
                            $missing[] = $field;
                            break;
                        }
                    }
                }
            } else {
                if (!isset($attrs[$field])) {
                    $missing[] = $field;
                }
            }
        }
        return $missing;
    }

    private function findForbiddenViolations(array $forbidden, array $attrs): array
    {
        $violations = [];
        foreach ($forbidden as $field) {
            [$top, $sub] = array_pad(explode('.', $field, 2), 2, null);

            if (!isset($attrs[$top])) continue;

            if ($sub === null) {
                $violations[] = "$field (should not be present)";
            } else {
                if (is_array($attrs[$top])) {
                    foreach ($attrs[$top] as $item) {
                        if (is_array($item) && array_key_exists($sub, $item)) {
                            $violations[] = "$field (should not be present in $top items)";
                            break;
                        }
                    }
                }
            }
        }
        return $violations;
    }

    // ─── Condition Text (for rule_trace) ───────────────────

    private function extractConditionText(array $condition): string
    {
        if (isset($condition['not'])) {
            return "NOT (" . $this->extractConditionText($condition['not']) . ")";
        }
        if (isset($condition['allOf'])) {
            return implode(' AND ', array_filter(array_map(
                fn($c) => $this->extractConditionText($c),
                $condition['allOf']
            )));
        }
        if (isset($condition['anyOf'])) {
            return "(" . implode(' OR ', array_filter(array_map(
                fn($c) => $this->extractConditionText($c),
                $condition['anyOf']
            ))) . ")";
        }
        if (isset($condition['properties'])) {
            $parts = [];
            foreach ($condition['properties'] as $field => $schema) {
                $inner = $schema;
                while (is_array($inner) && isset($inner['contains'])) $inner = $inner['contains'];
                while (is_array($inner) && isset($inner['items']))    $inner = $inner['items'];
                if (is_array($inner) && isset($inner['properties'])) {
                    foreach ($inner['properties'] as $sub => $ss) {
                        if (is_array($ss) && isset($ss['enum'])) {
                            $vals = implode('|', array_map(fn($v) => json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $ss['enum']));
                            $parts[] = "$field.$sub=$vals";
                        }
                    }
                } elseif (is_array($inner) && isset($inner['required'])) {
                    $parts[] = "$field has " . implode(',', $inner['required']);
                } else {
                    $parts[] = "$field is present";
                }
            }
            return implode(' AND ', array_filter($parts));
        }
        if (isset($condition['required'])) {
            return "has: " . implode(', ', $condition['required']);
        }
        return '';
    }
}
