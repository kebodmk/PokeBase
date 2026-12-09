# API: /transactions/

Requests that change data must come from a logged-in user: send the `pokebase_session` cookie issued by `POST /api/users/login` (browsers send it automatically). The `X-User-Id` header is no longer accepted. Add and update require a Manager or Employee; delete requires a Manager.

    No, expired, or logged-out session -> HTTP 401
    Role not allowed -> HTTP 403

## POST /api/transactions/add

Adds the transaction row, then an `exchanged_cards` row for each entry in `cards`.
Each card entry either points at an existing card with `card_id`, or includes the full card information, in which case the card is created first.
All input is validated before anything is written. If a database error happens partway through, the rows this request already inserted are removed.

*date* **required, YYYY-MM-DD** <br>
*user_id* **not sent, set to the logged-in user** <br>
*sold_for* **optional, number or null: positive for money received, negative for money paid out** <br>
*cards* **optional, list of card entries**

Card entry:

*recieved* **required, true if the card came in, false if it went out** <br>
*card_id* **an existing card**, or the card fields from `POST /api/cards/add`

```json
{
  "date": "2026-10-22",
  "sold_for": 20.00,
  "cards": [
    { "card_id": 12, "recieved": false },
    { "recieved": true, "name": "Mewtwo", "set": "Base", "set_num": "10/102", "lang": "EN",
      "price": 30.00, "price_date": "2026-10-22", "printing": "Holo" }
  ]
}
```

A new card's numeric *set_num* is padded by the database trigger (`10/102` is saved as `010/102`).

The response includes the transaction and its cards.

    Post -> HTTP 201
    Not Post -> HTTP 405
    Invalid transaction or card fields -> HTTP 400 (errors for card entries are prefixed with cards[index])
    Database error while saving -> HTTP 500

## GET /api/transactions/get

Lists transactions, newest first (highest `trans_id`), one page at a time. No login is required.

Every parameter is optional. A transaction matches when at least one of its cards meets all the card filters sent.

*?name=* **partial match on the card name** <br>
*?set=* <br>
*?set_num=* <br>
*?condition=* <br>
*?lang=* **exact match** <br>
*?page=* **default 1. A page past the end returns the last page** <br>
*?per_page=* **default 20, from 1 to 100**

A full `set_num` is padded to 3 digits on each side of the slash before matching (`9/39` becomes `009/039`).

Response:

```json
{
  "success": true,
  "count": 1,
  "total": 1,
  "page": 1,
  "per_page": 20,
  "total_pages": 1,
  "transaction": [
    {
      "trans_id": 7,
      "date": "2026-10-22",
      "user_id": 3,
      "user_name": "Sam Lee",
      "sold_for": 20.00,
      "card_count": 2,
      "card_names": "Pikachu, Mewtwo",
      "received_names": "Mewtwo",
      "sold_names": "Pikachu",
      "total_card_value": 35.00,
      "received_count": 1
    }
  ]
}
```

*transaction* is a list, even with one result. *user_name* is the user's first and last name, or null if none is found. *total_card_value* adds up the current price of every card in the transaction, both received and sold.

    Get -> HTTP 200
    Not Get -> HTTP 405

## PUT /api/transactions/update/{trans_id}

JSON body: any of *date*, *user_id*, *sold_for*. Only the fields sent are changed. Use `/api/exchanged_cards` to change the cards on a transaction.

    Put -> HTTP 200
    Not Put -> HTTP 405
    Invalid id or fields / no fields sent -> HTTP 400
    Transaction not found -> HTTP 404

## DELETE /api/transactions/delete/{trans_id}

Deletes the transaction and its `exchanged_cards` rows. The cards themselves are kept.

    Delete -> HTTP 200
    Not Delete -> HTTP 405
    Invalid id -> HTTP 400
    Transaction not found -> HTTP 404
    Database error while deleting -> HTTP 500