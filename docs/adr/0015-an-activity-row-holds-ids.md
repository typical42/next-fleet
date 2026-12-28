# An Activity Row holds ids; the erasure writes into the Activity app's tables

NextFleet publishes bookings, handovers, entries, reminders, access and a vehicle's Status to Nextcloud's Activity app.
That app keeps its rows in `activity` for 365 days by default, and each mail in `activity_mq` until it is sent.
It stores one copy per reader, and it renders each copy again on every read: in the stream, its API, a mail and a push.

**A row holds ids, not words.**
It holds the vehicle's id, the record's uuid and kind, and the event.
It also holds what the record cannot tell later: a booking's span at the event, the size of an import, the grantee and the role given, and when a deleted status was deleted.
Its parameters name who did it too, besides its author column.
The Activity app builds a mail from `activity_mq`, which has no author column.
It holds no name, no plate, no title and no amount.
`parse` looks those up on each read, in the reader's language.
So a renamed vehicle, a changed display name or a new language shows at once.

**Each read asks again.**
A row goes to everyone who sees the vehicle when it is published, except the person who did it.
Another's expense goes only to those who may see its amount then: a copy that `parse` skips would still queue a mail with nothing in it.
An access row too: every holder sees under "Who can see this vehicle" who has access now, and in which role; the row tells them when that changed.
Access can end later.
So `parse` asks again whether the reader sees the vehicle, and whether the record still lives.
A reader who lost the vehicle, or who may not see the costs of another's expense, gets no row.
The Activity app drops a row whose `parse` throws, so a skipped row is never shown.

**The erasure writes into another app's tables.**
An Activity Row names its author by uid, in its author column and its parameters, and an access row names its grantee.
The Activity app keeps the author's rows when the author's account is deleted.
It deletes only the rows where the account is the reader.
So the uid of an erased driver would stay in other people's rows for a year.
That breaks the promise of [ADR 0008](0008-erasing-a-driver-pseudonymises.md).
So the erasure replaces the uid with the pseudonym in NextFleet's rows of `activity` and `activity_mq`, if those tables exist.
It touches only rows where `app` is `nextfleet`.
A background job does it in batches, up to the highest row id when the account was deleted: the deletion request stays short, and an account made again under the uid keeps its own rows.
SQL only narrows the rows down; the match is on each row's parameters, decoded as JSON in PHP, so it never changes a uid that only contains the erased one.
It also deletes the copies the erased account held, which the Activity app leaves when it is off at the deletion.
Writing into another app's table is a coupling.
The other way was to store no uid at all.
But then the stream could not say who did what, which is the point of the feature.
