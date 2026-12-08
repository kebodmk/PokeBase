# API: /audits/

Requests that change data must come from a logged-in user: send the `pokebase_session` cookie issued by `POST /api/users/login` (browsers send it automatically). The `X-User-Id` header is no longer accepted. Add and update require a Manager or Employee; delete requires a Manager.

    No, expired, or logged-out session -> HTTP 401
    Role not allowed -> HTTP 403

## GET /api/audits/get?page=&per_page=

Requires a Manager. Gets one page of audits, newest first. *page* defaults to 1 (past the end gives the last page), *per_page* defaults to 20 (max 100).

Response: `audits` plus `count`, `total`, `page`, `per_page`, `total_pages`.

Get -> HTTP 200
Fail to Get -> HTTP 405

## POST /api/audits/add

JSON body:

*user_id* **not sent, set to the logged-in user** <br>
*date* **required, YYYY-MM-DD** <br>
*notes* **required, max 45 characters**

    Post -> HTTP 201
    Not Post -> HTTP 405
    Invalid fields -> HTTP 400

## PUT /api/audits/update/{audit_id}

JSON body: any of the fields from add. Only the fields sent are changed.

    Put -> HTTP 200
    Not Put -> HTTP 405
    Invalid id or fields / no fields sent -> HTTP 400
    Audit not found -> HTTP 404

## DELETE /api/audits/delete/{audit_id}

    Delete -> HTTP 200
    Not Delete -> HTTP 405
    Audit not found -> HTTP 404
