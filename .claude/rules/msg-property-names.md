# Msg property names: one word per concept

Raised by phlix-console-msg-016; enforced by S-msg-14. In an all-promoted-props
message namespace the property name IS the public API, so a concept gets exactly
one word across sibling classes:

- Poster cell identity: `public string $marker` — never `$ansi`. The producers
  (`PosterLoadResult`) already speak `marker`; DetailPosterLoadedMsg and
  ChildPosterLoadedMsg set the precedent.
- Open-command identifiers: `public string $mediaId` — never a bare `$id`.
  The property-word census arm of the S-msg-18 harness is the living count of
  the non-admin classes that already carry `$mediaId`; no numeral is pinned
  here, because a landing-time snapshot drifts the moment the family grows.
- Error-carrier text: `public string $reason` — never `$message`. Applies to
  the non-admin `src/Msg` classes (Cast*, Collections*, Federation*, Invite*,
  Playlist*, SharedWithMe*, Stats*, Transcoding*, Parental*).
- Supersession stamp: `public int $generation` — never `$seq` or `$epoch`
  [S-msg-006, finding console-msg-006]. The stamp whose whole job is "apply
  only if still the latest request" is one concept across the non-admin
  family; `SearchDebouncedMsg` (was `$seq`) and `DownloadTickMsg` (was
  `$epoch`) are the swept drift. Adjudicated distinct concept: the
  heartbeat/poll chain `$epoch` on the tick carriers (`NowPlayingTickMsg`,
  `AudiobookTickMsg`, `PhotoSlideTickMsg`, `CastStatusTickMsg`,
  `CastStatusLoadedMsg`) is a re-arm token for a self-sustaining tick chain,
  not a request supersession stamp — allowlisted in the supersession-stamp
  arm of the S-msg-18 harness, shrinking only. Admin* carriers keep their
  own `$seq`/`$epoch` attempt tokens (out of this sweep's scope, same
  exclusion as the reason/message arms).

Adjudicated: success-carrier text [S-msg-020, finding console-msg-021]. `reason`
is the ONE text word the non-admin family speaks, for error prose and for the
toast prose on a `*DoneMsg` alike — there is no separate success word, and the
ShowToastMsg `message` exception below is about the toast envelope, not licence
to name a Done carrier's field something else. A Done carrier keeps the field:
where the sentence varies per action it rides the server message with a
per-action fallback (`ParentalActionDoneMsg`) or an action token the screen
turns into a `Lang::t` sentence (`FederationShareActionDoneMsg`,
`SharedWithMeActionDoneMsg`, `TranscodingActionDoneMsg`). A denial/marker
carrier whose classification is its whole payload carries NO prose field:
freezing a `Lang::t` sentence into it duplicates wording the same screen
renders, so the screen builds the sentence at its own arm —
`AccessScheduleDeniedMsg` and `StreamLimitExceededMsg` are that shape [S-msg-020],
emitted bare by `PlayerScreen` from the classified session-create arms and
rendered there.

Documented exception: `src/Msg/ShowToastMsg.php` keeps `$message` because it
carries the toast text, not an error reason (noted in the class docblock and
allowlisted in the S-msg-18 harness). Admin* message classes keep `$message`
(they mirror the hub-side admin port names and are out of this sweep's scope).
