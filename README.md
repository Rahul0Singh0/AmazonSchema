# Amazon Schema Simplifier & Validator — Symfony API

## Folder Structure

Place files into your Symfony project like this:

```
your-symfony-project/
├── src/
│   ├── Controller/
│   │   └── SchemaController.php       ← API endpoints
│   └── Service/
│       ├── SchemaSimplifierService.php ← simplify logic
│       └── SchemaValidatorService.php  ← validate logic
```

No extra packages needed — uses only Symfony core.
Services are autowired automatically via Symfony's DI container.

---

## Endpoints

### POST /api/schema/simplify

Converts a raw allOf schema into a human-readable rule list.

**Request body** — two accepted formats:

Format A (bare array):
```json
[
  { "if": { "required": ["parentage_level"] }, "then": { "required": ["variation_theme"] } }
]
```

Format B (object with allOf key):
```json
{
  "allOf": [
    { "if": { "required": ["parentage_level"] }, "then": { "required": ["variation_theme"] } }
  ]
}
```

**Response:**
```json
{
  "success": true,
  "total_rules": 1,
  "rules": [
    {
      "rule": 1,
      "type": "conditional",
      "if": "has field(s): parentage_level",
      "then": ["REQUIRE: variation_theme"]
    }
  ]
}
```

---

### POST /api/schema/validate

Validates a product attribute payload against allOf schema rules.

**Request body:**
```json
{
  "schema": [
    { "if": { ... }, "then": { "required": ["headwear_size"] } }
  ],
  "payload": {
    "attributes": {
      "age_range_description": [{ "value": "Adult", "marketplace_id": "A21TJRUUN4KGV" }],
      "headwear_size": [{ "size_system": "as5", "size_class": "alpha", "size": "m" }]
    }
  }
}
```

**Response:**
```json
{
  "success": true,
  "summary": {
    "total_rules_evaluated": 19,
    "total_required_fields": 21,
    "missing_count": 0,
    "forbidden_violations": 0
  },
  "all_required_fields": [
    "age_range_description",
    "care_instructions",
    "headwear_size",
    "..."
  ],
  "missing_required_fields": [],
  "forbidden_field_violations": [],
  "active_constraints": [],
  "rule_trace": {
    "headwear_size": [
      "IF (NOT (parentage_level has value) OR NOT (parentage_level.value=parent)) → REQUIRE headwear_size"
    ]
  }
}
```

---

## Error Responses

All errors return:
```json
{
  "success": false,
  "error": "Description of what went wrong."
}
```

| Status | Meaning                          |
|--------|----------------------------------|
| 400    | Empty body or invalid JSON       |
| 422    | Missing required keys in body    |

---

## Testing with curl

```bash
# Simplify
curl -X POST http://localhost:8000/api/schema/simplify \
  -H "Content-Type: application/json" \
  -d @schema.json

# Validate
curl -X POST http://localhost:8000/api/schema/validate \
  -H "Content-Type: application/json" \
  -d '{
    "schema": [ ... ],
    "payload": { "attributes": { ... } }
  }'
```
