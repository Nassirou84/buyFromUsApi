# Driver delivery-list endpoints — design

## Intent / why

Drivers need to see their own work from the driver app: what's coming up over
the next several days, what's on today's run, and what they've already
finished. None of this exists yet — the only driver-scoped list today is
`GET /driver/{driver}/assign-deliveries`, which returns everything for a
driver with no date/completion slicing.

## Goals

- `GET /driver/assign-deliveries/upcoming` — every `AssignDelivery` run
  scheduled (`scheduledFor`) strictly after today, not yet completed, any
  `type` (delivery, return collection, redelivery-return), ordered soonest
  first. No day cap — admins may schedule arbitrarily far out.
- `GET /driver/assign-deliveries/today` — every run scheduled for today,
  any `type`, any completion state (a driver needs to see the whole day's
  plan including what's already done).
- `GET /driver/assign-deliveries/completed` — every run with
  `isCompleted = true`, any `type`, newest-completed first, paginated.
- All three resolve "which driver" from the authenticated user, never from
  a URL parameter — closing the class of bug described below.
- Fix `GET /driver/{driver}/assign-deliveries`: it currently checks only
  `is_granted('ROLE_ADMIN') or is_granted('ROLE_DRIVER')`, so any logged-in
  driver can read another driver's list by changing the `{driver}` path
  segment. Add the same ownership check `Order`'s `/customer/{customerId}/orders`
  already uses (`user.getId() == customerId`): here,
  `is_granted('ROLE_ADMIN') or user.getId() == driver`.

## Non-goals / anti-goals

- No change to `assignDelivery:driver`'s serialization group contents
  (`deliveryPin` / `estimatedArrivalTime` staying out of it is pre-existing
  and out of scope here).
- No change to how admins assign/schedule runs (`OrderController::batchAssignDelivery`).
- Not reusing generic API Platform filters (`assign_deliveries.search_filter` /
  `.order_filter`) for the date logic — "today" and "upcoming" are business
  rules (date-boundary comparisons), not generic field filters, so each gets
  its own repository finder + state provider instead.

## Constraints

- Must reuse the existing `assignDelivery:driver` normalization group (already
  scoped to driver-safe fields on `AssignDelivery` and `Order`).
- Must not accept a path/query driver id for the three new endpoints — the
  driver is always `$security->getUser()`.
- Providers live in `src/DataProvider` (this repo's convention for
  `ProviderInterface` implementations — see `NonAdminUsersProvider`,
  `PaymentMethodDataProvider`); repository query logic lives in
  `AssignDeliveryRepository` (currently an empty Maker stub).

## Approach

Only one approach fits the existing codebase conventions: extend the
`AssignDelivery` `#[ApiResource]` with three more `GetCollection` operations,
each backed by a dedicated `ProviderInterface` class that calls a dedicated
`AssignDeliveryRepository` finder. This mirrors the two patterns already used
side by side in this codebase for "a user's own list of X": `Order`'s
`/customer/{customerId}/orders` (Link + security expression) for the ownership
check style, and `User`'s `/api/users` (`NonAdminUsersProvider`) for the
custom-provider-with-pagination style. A plain `AbstractController` was
considered and rejected: it would duplicate API Platform's serialization
group/pagination machinery that the existing `AssignDelivery` resource
already provides for free.

## Decisions already made (for the plan to carry forward)

- "Upcoming": `scheduledFor > today`, `isCompleted = false`, all types,
  uncapped, ordered by `scheduledFor` ascending, pagination disabled (a
  driver's forward queue is expected to be short).
- "Today": `scheduledFor` within `[today 00:00, tomorrow 00:00)`, any
  completion state, all types, ordered by `scheduledFor` ascending,
  pagination disabled.
- "Completed": `isCompleted = true`, all types, ordered by `completedAt`
  descending, paginated (20/page, mirroring `Order`'s customer-orders
  `paginationItemsPerPage: 10` precedent but a bit larger since a trip
  history is read less often per item).
- A run with `scheduledFor = null` (not yet scheduled) must never appear in
  "upcoming" or "today".
