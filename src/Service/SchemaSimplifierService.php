<?php

namespace App\Service;

/**
 * Converts complex JSON Schema allOf conditional rules
 * into a simple, readable array structure.
 */
class SchemaSimplifierService
{
    // ─── Public API ────────────────────────────────────────

    /**
     * Simplify a JSON Schema allOf array into readable rule objects.
     *
     * @param  array $allOf  The allOf array from your schema
     * @return array         Simplified rule objects
     */
    public function simplifyAllOf(array $allOf): array
    {
        $simplified = [];
        foreach ($allOf as $idx => $rule) {
            $simplified[] = $this->simplifyRule($rule, $idx + 1);
        }
        return $simplified;
    }

    // ─── Rule Simplification ───────────────────────────────

    private function simplifyRule(array $rule, int $ruleNum): array
    {
        // Wrapper group (allOf with no if/then)
        if (!isset($rule['if']) && !isset($rule['then']) && isset($rule['allOf'])) {
            $subRules = [];
            foreach ($rule['allOf'] as $i => $sub) {
                $subRules[] = $this->simplifyRule($sub, $i + 1);
            }
            return [
                'rule'      => $ruleNum,
                'type'      => 'group',
                'sub_rules' => $subRules,
            ];
        }

        // Standard if/then(/else)
        $out = [
            'rule' => $ruleNum,
            'type' => 'conditional',
            'if'   => isset($rule['if']) ? $this->extractConditionText($rule['if']) : '(always)',
            'then' => isset($rule['then']) ? $this->extractRequirementText($rule['then']) : [],
        ];

        if (isset($rule['else'])) {
            $out['else'] = $this->simplifyElse($rule['else']);
        }

        return $out;
    }

    private function simplifyElse(array $rule): array
    {
        $out = [
            'if'   => isset($rule['if']) ? $this->extractConditionText($rule['if']) : null,
            'then' => isset($rule['then']) ? $this->extractRequirementText($rule['then']) : [],
        ];

        if (isset($rule['else'])) {
            $out['else'] = $this->simplifyElse($rule['else']);
        }

        return array_filter($out, fn($v) => $v !== null);
    }

    // ─── Condition Extraction ──────────────────────────────

    private function extractConditionText(array $condition, int $depth = 0): string
    {
        if (isset($condition['not'])) {
            $inner = $this->extractConditionText($condition['not'], $depth + 1);
            return "NOT ($inner)";
        }

        if (isset($condition['allOf'])) {
            $sub = array_map(
                fn($c) => $this->extractConditionText($c, $depth + 1),
                $condition['allOf']
            );
            return implode(' AND ', array_filter($sub));
        }

        if (isset($condition['anyOf'])) {
            $sub = array_map(
                fn($c) => $this->extractConditionText($c, $depth + 1),
                $condition['anyOf']
            );
            return '(' . implode(' OR ', array_filter($sub)) . ')';
        }

        if (isset($condition['required']) && isset($condition['properties'])) {
            $parts = [];
            foreach ($condition['properties'] as $field => $schema) {
                $parts[] = $this->extractFieldCondition($field, $schema);
            }
            return implode(' AND ', array_filter($parts));
        }

        if (isset($condition['required'])) {
            return 'has field(s): ' . implode(', ', $condition['required']);
        }

        return '';
    }

    private function extractFieldCondition(string $field, array $schema): string
    {
        $inner = $schema;

        // Drill through contains/items wrappers
        while (true) {
            if (isset($inner['contains'])) {
                $inner = $inner['contains'];
            } elseif (isset($inner['items'])) {
                $inner = $inner['items'];
            } else {
                break;
            }
        }

        if (isset($inner['properties'])) {
            foreach ($inner['properties'] as $subField => $subSchema) {
                if (isset($subSchema['enum'])) {
                    return "$field.$subField IN [" . $this->formatEnumValues($subSchema['enum']) . ']';
                }
            }
        }

        if (isset($inner['enum'])) {
            return "$field IN [" . $this->formatEnumValues($inner['enum']) . ']';
        }

        if (isset($inner['required'])) {
            return "$field has " . implode(', ', $inner['required']);
        }

        return "[$field is present]";
    }

    private function formatEnumValues(array $enum): string
    {
        $strs = array_map(
            fn($v) => is_bool($v) ? ($v ? 'true' : 'false') : (string) $v,
            $enum
        );

        if (count($strs) > 5) {
            $shown = implode(', ', array_slice($strs, 0, 5));
            return "$shown ... (+" . (count($strs) - 5) . ' more)';
        }

        return implode(', ', $strs);
    }

    // ─── Requirement Extraction ────────────────────────────

    private function extractRequirementText(array $then): array
    {
        $reqs = [];

        if (isset($then['required'])) {
            $reqs[] = 'REQUIRE: ' . implode(', ', $then['required']);
        }

        if (isset($then['not']['required'])) {
            $reqs[] = 'FORBID: ' . implode(', ', $then['not']['required']);
        }

        if (isset($then['properties'])) {
            foreach ($then['properties'] as $field => $schema) {
                array_push($reqs, ...$this->extractPropertyRequirements($field, $schema));
            }
        }

        return $reqs ?: ['(no explicit requirements)'];
    }

    private function extractPropertyRequirements(string $field, array $schema): array
    {
        $reqs = [];

        if (isset($schema['maxItems'])) {
            $reqs[] = "CONSTRAINT: $field maxItems=" . $schema['maxItems'];
        }
        if (isset($schema['minItems'])) {
            $reqs[] = "CONSTRAINT: $field minItems=" . $schema['minItems'];
        }

        $inner = $schema;
        while (isset($inner['items'])) {
            $inner = $inner['items'];
        }

        if (isset($inner['required'])) {
            $reqs[] = "REQUIRE: $field." . implode(', ', $inner['required']);
        }

        if (isset($inner['not']['required'])) {
            $reqs[] = "FORBID: $field." . implode(', ', $inner['not']['required']);
        }

        if (isset($inner['properties'])) {
            foreach ($inner['properties'] as $sub => $subSchema) {
                $fqn = "$field.$sub";

                if (isset($subSchema['enum'])) {
                    $reqs[] = "CONSTRAINT: $fqn must be [" . $this->formatEnumValues($subSchema['enum']) . ']';
                } elseif (isset($subSchema['not']['enum'])) {
                    $reqs[] = "CONSTRAINT: $fqn must NOT be [" . $this->formatEnumValues($subSchema['not']['enum']) . ']';
                } elseif (isset($subSchema['maxItems'])) {
                    $reqs[] = "CONSTRAINT: $fqn maxItems=" . $subSchema['maxItems'];
                } elseif (isset($subSchema['minItems'])) {
                    $reqs[] = "CONSTRAINT: $fqn minItems=" . $subSchema['minItems'];
                } elseif (isset($subSchema['multipleOf'])) {
                    $reqs[] = "CONSTRAINT: $fqn multipleOf=" . $subSchema['multipleOf'];
                } elseif (isset($subSchema['not']['required'])) {
                    $reqs[] = "FORBID: $fqn." . implode(', ', $subSchema['not']['required']);
                } elseif (isset($subSchema['required'])) {
                    $reqs[] = "REQUIRE: $fqn." . implode(', ', $subSchema['required']);
                }
            }
        }

        return $reqs;
    }
}
