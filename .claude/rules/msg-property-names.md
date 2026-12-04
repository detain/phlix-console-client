# Msg property names: one word per concept

Raised by phlix-console-msg-016; enforced by S-msg-14. In an all-promoted-props
message namespace the property name IS the public API, so a concept gets exactly
one word across sibling classes:

- Poster cell identity: `public string $marker` — never `$ansi`. The producers
  (`PosterLoadResult`) already speak `marker`; DetailPosterLoadedMsg and
  ChildPosterLoadedMsg set the precedent.
- Open-command identifiers: `public string $mediaId` — never a bare `$id`.
  Matches the 17 non-admin classes that already carry `$mediaId`.
- Error-carrier text: `public string $reason` — never `$message`. Applies to
  the non-admin `src/Msg` classes (Cast*, Collections*, Federation*, Invite*,
  Playlist*, SharedWithMe*, Stats*, Transcoding*, Parental*).

Documented exception: `src/Msg/ShowToastMsg.php` keeps `$message` because it
carries the toast text, not an error reason (noted in the class docblock and
allowlisted in the S-msg-18 harness). Admin* message classes keep `$message`
(they mirror the hub-side admin port names and are out of this sweep's scope).
