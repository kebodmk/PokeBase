# API: /cards/

Requests that change data must come from a logged-in user: send the `pokebase_session` cookie issued by `POST /api/users/login` (browsers send it automatically). The `X-User-Id` header is no longer accepted. Add, update and update-image require a Manager or Employee, as does reading stock; delete requires a Manager. Search needs no role.

    No, expired, or logged-out session -> HTTP 401
    Role not allowed -> HTTP 403

## GET /api/cards/search

Every parameter is optional. Each filter you add narrows the results (they are combined with AND). Sending none returns every card, one page at a time.

*?card_id=* **exact match** <br>
*?name=* **partial match** (e.g. `chu` matches Pikachu) <br>
*?set=* <br>
*?set_num=* <br>
*?lang=* <br>
*?condition=* <br>
*?printing=* <br>
*?grade=* **exact match** <br>
*?set_num_contains=* **partial match on the set number** (e.g. `9/3` matches `009/039`) <br>
*?price_date=* **YYYY-MM-DD** <br>
*?price_min=* <br>
*?price_max=* **price range, inclusive** <br>
*?in_inventory=1* **only cards in inventory: at least one `exchanged_cards` row with `recieved` not 0, and none with `recieved` = 0** <br>
*?dedupe=1* **one card per name, set number, set, printing and condition (the lowest `card_id`). Only works with `in_inventory=1`** <br>
*?page=* **default 1. A page past the end returns the last page** <br>
*?per_page=* **default 20, from 1 to 100**

A full `set_num` is padded to 3 digits on each side of the slash before matching (`9/39` becomes `009/039`).

Response:

    {
        "success": true,
        "count": 20,          // cards on this page
        "total": 57,          // matching cards across all pages
        "page": 1,
        "per_page": 20,
        "total_pages": 3,
        "cards": [ ... ]      // ordered by name, then card_id
    }

Status codes:

    Get -> HTTP 200
    Not Get -> HTTP 405
    Invalid price_date / price_min / price_max -> HTTP 400

## GET /api/cards/search?options=1

Returns the distinct sets and printings, for filter dropdowns. Add `in_inventory=1` to include only cards in inventory. Other search parameters are ignored.

    {
        "success": true,
        "sets": [ ... ],
        "printings": [ ... ]
    }

Status codes:

    Get -> HTTP 200
    Not Get -> HTTP 405

## GET /api/cards/stock/{card_id}

Requires a Manager or Employee. Counts the copies of a card in stock. Copies are cards with the same name, set, set number, language, printing, condition and grade.

*total* **copies on record, including cards with no transaction** <br>
*sold* **`exchanged_cards` rows for those copies with `recieved` = 0** <br>
*in_stock* **total minus sold, never below 0**

This differs from `in_inventory=1` on search, which leaves out cards with no transaction.

    {
        "success": true,
        "card_id": 12,
        "total": 3,
        "sold": 1,
        "in_stock": 2
    }

Status codes:

    Get -> HTTP 200
    Not Get -> HTTP 405
    Invalid id -> HTTP 400
    Card not found -> HTTP 404

## POST /api/cards/add

JSON body:

*name*, *set*, *set_num*, *lang* **required, max 45 characters** <br>
*price* **required, non-negative number** <br>
*price_date* **required, YYYY-MM-DD** <br>
*condition*, *printing*, *grade* **optional, max 45 characters**

A numeric *set_num* is saved with at least 3 digits on each side of the slash (`0/39` becomes `000/039`). Others, such as `TG05/TG30`, are saved as sent.

    Post -> HTTP 201
    Not Post -> HTTP 405
    Invalid card fields -> HTTP 400

## PUT /api/cards/update/{card_id}

JSON body: any of the fields from add. Only the fields sent are changed. Send `null` to clear an optional field. *set_num* is padded the same way as in add.

Sending *image_url* also applies that image to matching cards (same name and set number).

    Put -> HTTP 200
    Not Put -> HTTP 405
    Invalid id or fields / no fields sent -> HTTP 400
    Card not found -> HTTP 404

## POST /api/cards/update-image

Uploads a photo for every card with a given name and set number.

`multipart/form-data` body:

*image* **required, the photo file** <br>
*name* **required, exact match** <br>
*set_num* **required, exact match after padding** <br>
*replace* **optional. `1` overwrites existing images**

Without `replace=1`, only cards with no image are filled. With it, every matching card gets the new photo, and old image files that no card uses any more are deleted.

Response when an image was saved:

    {
        "success": true,
        "updated": true,
        "replaced": false,
        "old_files_deleted": 0,
        "cards_updated": 2,
        "image_url": "...",
        "message": "Image applied to 2 card(s)."
    }

If nothing needed changing, the response has `"updated": false` and a message.

Status codes:

    Post -> HTTP 200
    Not Post -> HTTP 405
    Missing name or set_num -> HTTP 400
    No matching card -> HTTP 404

## DELETE /api/cards/delete/{card_id}

    Delete -> HTTP 200
    Not Delete -> HTTP 405
    Card not found -> HTTP 404
    Card is part of a transaction -> HTTP 409