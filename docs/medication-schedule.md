# Medication schedules for the mobile client

Authenticated requests use `Authorization: Bearer <access token>` and JSON-LD.

- `GET /api/medication-schedule`: paginated collection (`member`, `totalItems`, `view.next`). Follow every page before grouping entries on the client.
- `POST /api/medication-schedule`: `{ "timeOfDay": "morning", "medicineId": 123 }`. Each request adds a separate entry and returns HTTP 201.
- `DELETE /api/medication-schedule/{medicationScheduleId}`: removes just this entry, HTTP 204. Unknown or another user's entry returns 404.

The exact time-of-day values are `morning`, `noon`, `evening`. Android's previous local keys `lunch` and `dinner` must map to `noon` and `evening` in API requests.
Multiple medicines may share a time of day; deleting one never removes its siblings or entries in another time of day. Repeated POSTs create independent entries; clients should disable saving while a request is pending and must not retry POST automatically.

Collection members and POST responses contain `medicationScheduleId`, `timeOfDay`, `medicineId`, `medicineName`, and the additive `medicineDescription` field. Existing clients remain compatible. No schema migration is required: the existing table already supports multiple entries per time of day.

Reminder clock times remain device-local in this change. One daily notification is configured per time of day, alongside its list of medicines. This API stores the medicine list, not the device's notification permissions or alarm settings.

Legacy Android preferences only stored a name and description, without an ID. Do not silently match these to a catalog ID or overwrite server entries: show them as local legacy entries until the user removes or reselects them.

Deploy this backend revision before installing the updated Android client. Verify two medicines in one time of day, deletion of just one, switching days' slots, and persistence after restarting the app. API regression tests are in `MedicationScheduleTest`; run them only in the disposable `compose.test.yaml` environment.
