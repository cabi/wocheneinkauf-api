# Privacy notice

This notice explains, as required by Art. 13 GDPR, which personal data the
Wocheneinkauf service on {{API_URL}} processes, why, and what rights you
have. It describes the worst case: everything the service could possibly
process. The service has no user accounts.

## Who is responsible

The controller is:

- **{{OPERATOR}}**
- Contact: {{CONTACT}}

## What the service is for

Wocheneinkauf is a shared shopping list. The server stores a list and
synchronises it between the devices of everyone who knows the list's code.
That is the only purpose of the processing.

## Which data is processed

- **List content:** the list name, the item texts, the names that users
  type in as the author of an item, whether an item is checked off, and the
  time an item was added. What you write into these fields is up to you –
  please do not enter sensitive information.
- **Photos** that users attach to items (max. {{MAX_PHOTO_MB}} MB each), and
  a small preview of each. The Android app and web client re-encode every photo before
  uploading it, which removes metadata such as location, camera model and
  time taken; the command line client removes it too and keeps only the
  image orientation. Photos uploaded by other clients are stored exactly as
  they were sent.
- **Remembered photos:** a photo can be remembered for the list with a
  label, so it is suggested again on the next shopping trip. Maximum number
  of remembered photos per list: {{MAX_PERSISTENT_PHOTOS}}.
- **The list code:** the server only stores a hash of it, not the code
  itself. It cannot show or recover a lost code.
- **Time of the last access** to a list, used for the automatic deletion
  described below.
- **Your IP address:** every connection transmits it. The server software
  uses it only in memory (RAM) to limit the number of requests per address
  (rate limiting against abuse). It is not written to disk and not logged
  by the server software; it is gone after at most one day or when the
  server restarts. A reverse proxy or the hosting provider in front of the
  server may log connections (usually IP address, time and requested
  address) for operation and security. If the operator does that, the
  operator informs you about it and how long those logs are kept.

The web page that opens a shared link is part of this service. The code in
such a link comes after the `#` and is not sent with the page request.
The browser client sends it in a header when accessing the list.

## Browser storage

The web client stores your chosen author name, list codes and names, active
list, language, recent emojis and the acknowledged privacy-notice version
in local browser storage. These remain on your device until you leave the
list or clear site data; clearing site data does not delete server lists.
Public application files and word suggestions may be cached locally. List
contents and photos are excluded from the PWA cache. A shared link's fragment
is not sent when loading the page. Subsequent list requests send the code
in the `X-Wocheneinkauf-List` header.

## Legal basis

- Art. 6(1)(b) GDPR: providing the service you use – storing and
  synchronising your list.
- Art. 6(1)(f) GDPR: legitimate interest in protecting the service against
  abuse and overload (rate limiting based on the IP address).

Providing data is neither a legal nor a contractual obligation. Without list
content the service cannot work; without the IP address no connection is
possible.

## What the service does not do

- No user accounts, no tracking, no analytics, no advertising, no cookies.
- No automated decision-making or profiling.
- No transfer to third parties. The only exception is the hosting provider
  that runs the server on behalf of the operator (as a processor). The
  server software itself does not transfer data to countries outside the
  EU; where the server is located depends on the operator's hosting.

## Security – please read

- Data is encrypted in transit (TLS/HTTPS) but stored **unencrypted** on
  the server. There is **no end-to-end encryption**: the operator and the
  hosting provider can technically read list contents and photos.
- **Anyone who has the link or the code of a list can read and change it.**
  Only share it with people who should have access.

## How long data is kept, and deletion

- Deleting an item (or clearing the checked-off items) removes it from the
  server immediately. Its photo stays as long as it is remembered or
  another item uses it.
- Moving an item keeps its previous contents for Undo for up to one hour
  plus the time until the next cleanup run. Original photos needed for Undo
  are protected for this hour before their normal deletion grace begins.
- Sharing several lists at once creates a bundle link. The server stores
  the codes of these lists encrypted; only the link can decrypt them. The
  bundle is deleted after {{BUNDLE_DAYS}} days plus the time until the next
  cleanup run; the lists themselves are not affected.
- Remembered photos stay until someone removes them from the remembered
  photos or the list is deleted.
- A photo that is neither remembered nor used by any item stays on the
  server for up to {{PHOTO_GRACE_MINUTES}} minutes plus the time until the
  server's next cleanup run (so that deleting can be undone), then it is
  deleted together with its preview.
- Leaving or deleting a list in the app only makes the app **forget** the
  list on your device. The list stays on the server for everyone else who
  has the code.
- The server deletes a list with everything in it, including all photos,
  automatically: a list without items after {{EMPTY_DAYS}} days without any
  access, a list with items after {{IDLE_DAYS}} days without any access.
  Every use of the list by any member counts as access.

## Your rights

You have the right to access (Art. 15 GDPR), rectification (Art. 16),
erasure (Art. 17), restriction of processing (Art. 18), data portability
(Art. 20) and to object to processing based on legitimate interest
(Art. 21). Much of this you can do yourself in the app: every member can
edit and delete items. For anything else, contact the operator (see above).
Because there are no accounts, the operator can only find a list if you
provide its code.

You also have the right to lodge a complaint with a data protection
supervisory authority (Art. 77 GDPR), in particular in the EU member state
where you live or work.
