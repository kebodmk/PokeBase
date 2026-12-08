# API: /inventory_tracker/

Requests that change data must come from a logged-in user: send the `pokebase_session` cookie issued by `POST /api/users/login` (browsers send it automatically). The `X-User-Id` header is no longer accepted. Add and update require a Manager or Employee; delete requires a Manager.

    No, expired, or logged-out session -> HTTP 401
    Role not allowed -> HTTP 403

## GET /api/inventory_tracker/get

Gets all information from the inventory_tracker table. The response also has `today` (the database's current date, YYYY-MM-DD) and `updated_today` (true if a snapshot already exists for `today`).

Get -> HTTP 200
Fail to Get -> HTTP 405

## POST /api/inventory_tracker/add

JSON body:

*date* **required, YYYY-MM-DD** <br>
*total_value* **required, non-negative number**

    Post -> HTTP 201
    Not Post -> HTTP 405
    Invalid fields -> HTTP 400
    Snapshot already exists for today (database date) -> HTTP 409

## PUT /api/inventory_tracker/update/{inv_id}

JSON body: any of the fields from add. Only the fields sent are changed.

    Put -> HTTP 200
    Not Put -> HTTP 405
    Invalid id or fields / no fields sent -> HTTP 400
    Inventory snapshot not found -> HTTP 404

## DELETE /api/inventory_tracker/delete/{inv_id}

    Delete -> HTTP 200
    Not Delete -> HTTP 405
    Inventory snapshot not found -> HTTP 404
