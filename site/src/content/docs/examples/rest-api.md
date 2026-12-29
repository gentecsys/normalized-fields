---
title: REST API
description: Read, write, filter and count fields over HTTP.
sidebar:
  order: 6
---

The fields need `show_in_rest`, and `rest_filterable` to filter by them: see [Register fields](/examples/register-fields/#show-a-field-in-rest).

## Read and write the fields of a post

```bash
curl -u editor:application-password https://example.com/wp-json/nfields/v1/post/8/fields
```

```json title="Response"
{
	"id": 8,
	"type": "post",
	"fields": { "start_date": "20270115", "price": "25", "category": [ "music" ] }
}
```

```bash
curl -u editor:application-password -X PATCH \
  -H 'Content-Type: application/json' -d '{"fields":{"price":30}}' \
  https://example.com/wp-json/nfields/v1/post/8/fields
```

## Filter from the browser

Public and cacheable, with no login:

```js
const url = new URL( '/wp-json/nfields/v1/query/event', location.origin );
url.searchParams.set( 'where[price][lte]', '20' );
url.searchParams.set( 'orderby', 'start_date' );
url.searchParams.set( 'fields', 'start_date,price' );

const { items, total, next } = await ( await fetch( url ) ).json();
```

```json title="Response"
{
	"items": [
		{ "id": 9, "title": "Street Food Fair", "link": "https://example.com/event/street-food-fair/", "start_date": "20270203", "price": "0" },
		{ "id": 10, "title": "Gallery Opening", "link": "https://example.com/event/gallery-opening/", "start_date": "20270310", "price": "12.5" }
	],
	"total": 2,
	"total_capped": false,
	"next": null
}
```

When `next` isn't `null`, send it back as `after` to get the next page. The server may answer with a redirect to the same query in a standard order, so that caches keep one copy; `fetch` and browsers follow it.

## Counts for filter buttons

```bash
curl 'https://example.com/wp-json/nfields/v1/facets/event?facets=category'
```

```json title="Response"
{
	"facets": {
		"category": [
			{ "value": "music", "label": "Music", "count": 2 },
			{ "value": "art", "label": "Art", "count": 1 },
			{ "value": "food", "label": "Food", "count": 1 }
		]
	},
	"total": 3,
	"total_capped": false
}
```

## In core's own endpoints

```bash
curl -g 'https://example.com/wp-json/wp/v2/event?nfields[any][category]=food&_fields=id,nfields'
```

```json title="Response"
[ { "id": 9, "nfields": { "start_date": "20270203", "price": "0", "category": [ "food", "music" ] } } ]
```

All parameters: [REST API and Blocks](/rest-api-and-blocks/).
