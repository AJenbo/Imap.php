# Changelog

## 1.0.0 - unreleased

Responses are now read the way the protocol describes: up to the tagged
completion of the command, with literals read by their length, instead of
guessing where a response ends from the first line that looks like a status.
That fixes a command getting the response to the previous one, a response
ending early on a line in a message that looks like a status (e.g. `* NO`),
and an endless loop when the connection was lost.

### Changed (breaking)

- Requires PHP 8.1 and mbstring.
- `fetch()` returns the data items for each message, parsed (see the README),
  keyed by UID if `$uid` is set, instead of the raw response.
- `store()` returns the updated flags in the same form as `fetch()`.
- `search()` returns ints.
- The source is in `src/`.

### Added

- `move()`, using MOVE where the server supports it.
- `logout()`.
- A `$timeout` for the constructor, the server is given 30 seconds by default.
- `select()` returns `readonly`.
- Logging in to a server that greets with PREAUTH.
- Synchronizing literals, and LITERAL- (RFC 7888), for APPEND and for user
  names and passwords with 8-bit characters.
- `openSocket()` can be overridden to connect in some other way.

### Fixed

- `search()` never returned anything.
- AUTHENTICATE PLAIN without SASL-IR failed with a fatal error, and
  AUTHENTICATE LOGIN didn't follow the protocol.
- The LOGIN command sent the user name and password unquoted.
- `status()` failed when asked for more than one item, or when the server
  didn't quote the mailbox name.
- `listMailboxes()` missed mailboxes with unquoted or literal names, and
  mailboxes without a hierarchy delimiter (NIL).
- `select()` never found PERMANENTFLAGS.
- Mailbox names with `"` or `\` were not escaped.
- `append()` returned the UID as a string; LF line endings in the message are
  now sent as CRLF.
- `delete()` and `rename()` no longer require the selected mailbox to be
  closed first, which expunged it.
- An untagged NO in response to FETCH (e.g. "Invalid message sequence
  number") is now an exception.
- The destructor no longer fails if the connection is already gone.
