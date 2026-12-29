# Normalized Fields: guide for AI agents

Normalized Fields (NF) is a WordPress plugin that stores custom field data in typed database tables and keeps the ACF PHP API. You reach it through WordPress's Abilities API. Each ability below has a name, a JSON input schema and a JSON output schema.

## Rules

- Call `nfields/describe-schema` before anything else, and never guess collection names, field names or field keys.
- Abilities that save data are marked **write**. They work only when an administrator has turned on AI writes in the NF settings; otherwise they return an error.
- Every call is checked against the capabilities of the user you authenticate as. A refused call returns an error; do not retry it with other credentials.
- Queries are JSON filters on exposed fields, never SQL.

## How to call an ability

Use core's Abilities REST routes under `/wp-json/wp-abilities/v1/`. Authenticate with an application password of a user who has the needed capability (HTTP Basic auth).

- List the abilities: `GET /wp-json/wp-abilities/v1/abilities?category=nfields`
- Run a read ability: `GET /wp-json/wp-abilities/v1/abilities/<name>/run?input[<key>]=<value>`
- Run any other ability: `POST` on the same route with a JSON body `{"input": { ... }}`; abilities that delete use `DELETE` with the same body. Each ability below names its method.

## Abilities

### `nfields/count`

**Count posts by field values** (read)

Counts the posts that match the same JSON filters as nfields/query.

Method: `GET`

Needs: any signed-in user; counts are limited to what that user may read

Input schema:

```json
{
    "type": "object",
    "properties": {
        "post_type": {
            "type": "string"
        },
        "spec": {
            "type": "object",
            "description": "Same keys as the REST /query parameters: where, any, all, related, row, tax, search, status."
        }
    },
    "required": [
        "post_type"
    ],
    "additionalProperties": false
}
```

Output schema:

```json
{
    "type": "object",
    "properties": {
        "total": {
            "type": [
                "integer",
                "null"
            ]
        },
        "total_capped": {
            "type": "boolean"
        }
    },
    "required": [
        "total"
    ]
}
```

Example input:

```json
{
    "post_type": "example"
}
```

### `nfields/create-post-type`

**Create post type** (write)

Creates a definition. Off until an administrator allows AI changes to post types and taxonomies in the NF settings.

Method: `POST`

Needs: the NF admin capability (manage_options), and AI changes to post types and taxonomies on

Input schema:

```json
{
    "type": "object",
    "properties": {
        "settings": {
            "type": "object",
            "description": "Definition settings, as the admin form saves them. The get ability shows the names; unknown names are refused."
        },
        "dry_run": {
            "type": "boolean",
            "description": "Validate only: return the resulting definition and change nothing."
        }
    },
    "required": [
        "settings"
    ],
    "additionalProperties": false
}
```

Output schema:

```json
{
    "type": "object"
}
```

Example input:

```json
{
    "settings": {}
}
```

### `nfields/create-taxonomy`

**Create taxonomy** (write)

Creates a definition. Off until an administrator allows AI changes to post types and taxonomies in the NF settings.

Method: `POST`

Needs: the NF admin capability (manage_options), and AI changes to post types and taxonomies on

Input schema:

```json
{
    "type": "object",
    "properties": {
        "settings": {
            "type": "object",
            "description": "Definition settings, as the admin form saves them. The get ability shows the names; unknown names are refused."
        },
        "dry_run": {
            "type": "boolean",
            "description": "Validate only: return the resulting definition and change nothing."
        }
    },
    "required": [
        "settings"
    ],
    "additionalProperties": false
}
```

Output schema:

```json
{
    "type": "object"
}
```

Example input:

```json
{
    "settings": {}
}
```

### `nfields/delete-post-type`

**Delete post type** (write, destructive)

Deletes an NF-held definition. The posts or terms stay in the database; the answer says how many there are. Off until an administrator allows AI changes to post types and taxonomies in the NF settings.

Method: `DELETE`

Needs: the NF admin capability (manage_options), and AI changes to post types and taxonomies on

Input schema:

```json
{
    "type": "object",
    "properties": {
        "key": {
            "type": "string"
        },
        "dry_run": {
            "type": "boolean",
            "description": "Validate only: return the resulting definition and change nothing."
        }
    },
    "required": [
        "key"
    ],
    "additionalProperties": false
}
```

Output schema:

```json
{
    "type": "object"
}
```

Example input:

```json
{
    "key": "example"
}
```

### `nfields/delete-taxonomy`

**Delete taxonomy** (write, destructive)

Deletes an NF-held definition. The posts or terms stay in the database; the answer says how many there are. Off until an administrator allows AI changes to post types and taxonomies in the NF settings.

Method: `DELETE`

Needs: the NF admin capability (manage_options), and AI changes to post types and taxonomies on

Input schema:

```json
{
    "type": "object",
    "properties": {
        "key": {
            "type": "string"
        },
        "dry_run": {
            "type": "boolean",
            "description": "Validate only: return the resulting definition and change nothing."
        }
    },
    "required": [
        "key"
    ],
    "additionalProperties": false
}
```

Output schema:

```json
{
    "type": "object"
}
```

Example input:

```json
{
    "key": "example"
}
```

### `nfields/describe-schema`

**Describe the field schema** (read)

Lists the collections and fields that the REST API exposes, with their types.

Method: `GET`

Needs: edit_posts

Input schema:

```json
{
    "type": "object",
    "properties": {},
    "additionalProperties": false,
    "default": []
}
```

Output schema:

```json
{
    "type": "object",
    "properties": {
        "collections": {
            "type": "array",
            "items": {
                "type": "object"
            }
        }
    },
    "required": [
        "collections"
    ]
}
```

Example input:

```json
{}
```

### `nfields/export-registrations`

**Export post type and taxonomy registrations** (read)

Exports NF-held post types and taxonomies as JSON or as PHP for a theme or plugin.

Method: `GET`

Needs: the NF admin capability (manage_options)

Input schema:

```json
{
    "type": "object",
    "properties": {
        "format": {
            "type": "string",
            "enum": [
                "json",
                "php"
            ]
        },
        "post_types": {
            "type": "array",
            "items": {
                "type": "string"
            }
        },
        "taxonomies": {
            "type": "array",
            "items": {
                "type": "string"
            }
        }
    },
    "additionalProperties": false,
    "default": []
}
```

Output schema:

```json
{
    "type": "object"
}
```

Example input:

```json
{}
```

### `nfields/get-fields`

**Read the fields of one object** (read)

Reads the exposed field values of one post, term, user, comment or options page, as the REST API does.

Method: `GET`

Needs: any signed-in user; the object is checked per call

Input schema:

```json
{
    "type": "object",
    "properties": {
        "type": {
            "type": "string",
            "enum": [
                "post",
                "term",
                "user",
                "comment",
                "options"
            ]
        },
        "id": {
            "type": [
                "string",
                "integer"
            ]
        },
        "fields": {
            "type": "array",
            "items": {
                "type": "string"
            },
            "maxItems": 50,
            "description": "Field names; sub.name reads one sub field. Default: all exposed fields."
        }
    },
    "required": [
        "type",
        "id"
    ],
    "additionalProperties": false
}
```

Output schema:

```json
{
    "type": "object",
    "properties": {
        "id": {
            "type": [
                "string",
                "integer"
            ]
        },
        "type": {
            "type": "string"
        },
        "fields": {
            "type": [
                "object",
                "array"
            ]
        }
    }
}
```

Example input:

```json
{
    "type": "post",
    "id": 1
}
```

### `nfields/get-post-type`

**Get post type** (read)

Reads one definition with its settings.

Method: `GET`

Needs: the NF admin capability (manage_options)

Input schema:

```json
{
    "type": "object",
    "properties": {
        "key": {
            "type": "string"
        }
    },
    "required": [
        "key"
    ],
    "additionalProperties": false
}
```

Output schema:

```json
{
    "type": "object"
}
```

Example input:

```json
{
    "key": "example"
}
```

### `nfields/get-taxonomy`

**Get taxonomy** (read)

Reads one definition with its settings.

Method: `GET`

Needs: the NF admin capability (manage_options)

Input schema:

```json
{
    "type": "object",
    "properties": {
        "key": {
            "type": "string"
        }
    },
    "required": [
        "key"
    ],
    "additionalProperties": false
}
```

Output schema:

```json
{
    "type": "object"
}
```

Example input:

```json
{
    "key": "example"
}
```

### `nfields/health`

**Report NF health** (read)

Reports the schema version, background jobs, cache and limits.

Method: `GET`

Needs: manage_options

Input schema:

```json
{
    "type": "object",
    "properties": {},
    "additionalProperties": false,
    "default": []
}
```

Output schema:

```json
{
    "type": "object",
    "properties": {
        "schema": {
            "type": "object"
        },
        "jobs": {
            "type": "array"
        }
    },
    "required": [
        "schema"
    ]
}
```

Example input:

```json
{}
```

### `nfields/list-post-types`

**Post types** (read)

Lists the NF-held and code-registered definitions, each with a source flag.

Method: `GET`

Needs: the NF admin capability (manage_options)

Input schema:

```json
{
    "type": "object",
    "properties": {},
    "additionalProperties": false,
    "default": []
}
```

Output schema:

```json
{
    "type": "object"
}
```

Example input:

```json
{}
```

### `nfields/list-taxonomies`

**Taxonomies** (read)

Lists the NF-held and code-registered definitions, each with a source flag.

Method: `GET`

Needs: the NF admin capability (manage_options)

Input schema:

```json
{
    "type": "object",
    "properties": {},
    "additionalProperties": false,
    "default": []
}
```

Output schema:

```json
{
    "type": "object"
}
```

Example input:

```json
{}
```

### `nfields/query`

**Query posts by field values** (read)

Runs the same JSON query as the REST /query route: filters on exposed fields, sorting, paging. Never SQL.

Method: `GET`

Needs: any signed-in user; results are limited to what that user may read

Input schema:

```json
{
    "type": "object",
    "properties": {
        "post_type": {
            "type": "string"
        },
        "spec": {
            "type": "object",
            "description": "Same keys as the REST /query parameters: where, any, all, related, row, tax, search, status, orderby, order, fields, embed."
        },
        "limit": {
            "type": "integer",
            "minimum": 1,
            "maximum": 100,
            "description": "Items per page. Default: the REST route default."
        },
        "page": {
            "type": "integer",
            "minimum": 1
        },
        "after": {
            "type": "string"
        },
        "count": {
            "type": "string",
            "enum": [
                "exact",
                "capped",
                "none"
            ]
        }
    },
    "required": [
        "post_type"
    ],
    "additionalProperties": false
}
```

Output schema:

```json
{
    "type": "object",
    "properties": {
        "items": {
            "type": "array"
        },
        "total": {
            "type": [
                "integer",
                "null"
            ]
        },
        "total_capped": {
            "type": "boolean"
        },
        "next": {
            "type": [
                "string",
                "null"
            ]
        }
    }
}
```

Example input:

```json
{
    "post_type": "example"
}
```

### `nfields/update-fields`

**Save field values of one object** (write)

Saves field values of one post, term, user, comment or options page, as PATCH on the REST fields route does: the user needs the edit capability, every value is validated, and nothing is saved if one fails. Off until an administrator allows AI writes in the NF settings.

Method: `POST`

Needs: AI writes on, and the edit capability for the object

Input schema:

```json
{
    "type": "object",
    "properties": {
        "type": {
            "type": "string",
            "enum": [
                "post",
                "term",
                "user",
                "comment",
                "options"
            ]
        },
        "id": {
            "type": [
                "string",
                "integer"
            ]
        },
        "fields": {
            "type": "object",
            "minProperties": 1,
            "description": "Field name to new value."
        }
    },
    "required": [
        "type",
        "id",
        "fields"
    ],
    "additionalProperties": false
}
```

Output schema:

```json
{
    "type": "object",
    "properties": {
        "id": {
            "type": [
                "string",
                "integer"
            ]
        },
        "type": {
            "type": "string"
        },
        "fields": {
            "type": [
                "object",
                "array"
            ]
        }
    }
}
```

Example input:

```json
{
    "type": "post",
    "id": 1,
    "fields": {}
}
```

### `nfields/update-post-type`

**Update post type** (write)

Changes the settings of an NF-held definition; settings not sent stay. Off until an administrator allows AI changes to post types and taxonomies in the NF settings.

Method: `POST`

Needs: the NF admin capability (manage_options), and AI changes to post types and taxonomies on

Input schema:

```json
{
    "type": "object",
    "properties": {
        "key": {
            "type": "string"
        },
        "settings": {
            "type": "object",
            "description": "Definition settings, as the admin form saves them. The get ability shows the names; unknown names are refused."
        },
        "dry_run": {
            "type": "boolean",
            "description": "Validate only: return the resulting definition and change nothing."
        }
    },
    "required": [
        "key",
        "settings"
    ],
    "additionalProperties": false
}
```

Output schema:

```json
{
    "type": "object"
}
```

Example input:

```json
{
    "key": "example",
    "settings": {}
}
```

### `nfields/update-taxonomy`

**Update taxonomy** (write)

Changes the settings of an NF-held definition; settings not sent stay. Off until an administrator allows AI changes to post types and taxonomies in the NF settings.

Method: `POST`

Needs: the NF admin capability (manage_options), and AI changes to post types and taxonomies on

Input schema:

```json
{
    "type": "object",
    "properties": {
        "key": {
            "type": "string"
        },
        "settings": {
            "type": "object",
            "description": "Definition settings, as the admin form saves them. The get ability shows the names; unknown names are refused."
        },
        "dry_run": {
            "type": "boolean",
            "description": "Validate only: return the resulting definition and change nothing."
        }
    },
    "required": [
        "key",
        "settings"
    ],
    "additionalProperties": false
}
```

Output schema:

```json
{
    "type": "object"
}
```

Example input:

```json
{
    "key": "example",
    "settings": {}
}
```
