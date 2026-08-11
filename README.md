# Podvision CTV — architecture reference

Reference implementation of the four mechanics you asked about, written against
the Podvision spec: the syndication engine, Roku EPG focus handling, the ad
break state machine, and cross-device Continue Watching.

**What this repo is.** Working code for the parts of the build where the design
decision is the whole job. It is not a running application: there is no Bunny
account, no Maestro credentials, no GAM inventory behind it, and the Laravel
side is the domain layer rather than a booted framework install. It is here so
the engineering can be read and argued with before either of us commits to a
sixteen week schedule.

**What the prototype is.** `prototype/` holds the clickable portal you already
saw. Single file, Alpine and Tailwind, built to agree the product before any of
this exists. UI only, and always was.

---

## Where to look

| You asked about | Read this |
| --- | --- |
| Feeds and content_mappings schema | [`backend/database/migrations/`](backend/database/migrations) |
| Normalization without hardcoding | [`PayloadNormalizer.php`](backend/app/Services/Syndication/PayloadNormalizer.php) |
| Proof it holds | [`NormalizesAnyProviderTest.php`](backend/tests/Feature/Syndication/NormalizesAnyProviderTest.php) |
| `onKeyEvent` focus and recycling | [`EpgGrid.brs`](roku/components/EPG/EpgGrid.brs) |
| Ad node swap, no black frames | [`AdController.brs`](roku/components/Player/AdController.brs) |
| 3 second VAST budget | [`VastFetchTask.brs`](roku/components/Player/VastFetchTask.brs) |
| Continue Watching conflicts | [`ProgressSynchronizer.php`](backend/app/Services/Playback/ProgressSynchronizer.php) |
| Proof it holds | [`ProgressConflictTest.php`](backend/tests/Feature/Playback/ProgressConflictTest.php) |

---

## 1. Syndication: mapping lives in rows, not in PHP

Three tables. `feeds` is how to fetch a provider. `content_mappings` is what
their fields mean, one row per canonical field. `contents` is the canonical
schema every client app reads.

```
feeds ──< content_mappings          contents
  how to fetch      what it means      what everything downstream sees
```

A provider is added by inserting rows. There is no provider name anywhere in
the engine, and a test asserts that, so a future "quick check for provider X"
cannot reach main.

The mapping screen is driven by `FieldTreeInspector`, which walks a sample
payload, returns every addressable path with the provider's real value beside
it, and suggests likely matches. The operator clicks source field onto canonical
field. They never type an expression.

Three details that decide whether this survives real feeds:

- **MRSS namespaces.** `//media:content` matches nothing unless the prefix is
  registered against the exact URI the document declares. Prefixes are stored
  per feed and anything the document declares itself is auto-registered on top.
- **Transformers are a closed set.** Duration arrives as `3725`, `01:02:05` and
  `PT1H2M5S` from three providers. Which one a feed speaks is configuration.
  Arbitrary operator-supplied transformation logic would be a code execution
  surface, so the list is fixed and the admin picks from it.
- **Hashing the canonical form, not the payload.** Providers reorder keys
  between fetches. Hash the raw body and every item reports as changed on every
  sync, and an hourly job rewrites the entire table forever.

`NormalizesAnyProviderTest` takes an MRSS feed and a nested JSON feed that share
no field name, no format and no vocabulary, and asserts they produce the
identical canonical row.

## 2. Roku EPG: the render thread is the constraint

`onKeyEvent` runs between two frames. Everything in it is integer arithmetic and
array reads. No allocation, no date parsing, no tree walks.

- **Neighbour resolution is time-based, not index-based.** Pressing down from a
  three hour movie lands on whatever is airing at the same minute in the next
  channel. Programs are pre-sorted in the loader task so this is a binary
  search. A linear scan is fine for one press and not fine when someone holds
  the down arrow through sixty channels.
- **An anchor minute survives vertical movement.** Without it, moving up a
  channel throws the user back to 6am.
- **One focus ring, not per-tile `setFocus`.** Handing SceneGraph's focus
  traversal ninety live nodes means it re-evaluates the chain on every press.
  One moving rectangle is O(1) and looks identical.
- **A fixed pool of about ninety tiles.** Sixty channels across six hours is
  roughly two thousand nodes. Creating them is a multi-second stall and holding
  them is an out-of-memory crash on a 512MB stick.
- **Key repeat is coalesced on a 90ms timer.** The cursor moves immediately so
  input stays responsive; the layout pass happens once when the user stops.
  This is the single biggest perceived-performance win on older hardware.

`EpgLoaderTask` does the HTTP, the JSON, the date arithmetic and the sorting off
thread, and reduces every timestamp to integer minutes before the grid sees it.

## 3. Ad breaks: two Video nodes, one decoder handoff

**The component: two SceneGraph `Video` nodes**, both created at init and both
parented for the player's lifetime. The second is held at `control = "prebuffer"`,
which fills the ad's buffer without starting playback and without taking the
decoder.

Setting `content` on a playing `Video` node tears down the decoder and rebuilds
it. That teardown *is* the black frame. No amount of preloading into the same
node fixes it, because one node cannot hold two decoders.

State machine: `content → prefetching → armed → ad → resuming → content`.

The swap ordering is the trick, and reversing any two steps reintroduces the
flash:

1. ad node visible, while content is still decoding underneath it
2. ad `control = "play"` — buffer already full, so this is a handoff not a fetch
3. content `control = "pause"` — never `stop`, which releases the decoder and
   costs a second black frame on the way back
4. content node hidden, once the ad is demonstrably on screen

**On the 3 second budget.** RAF's `getAds()` is a blocking call with no timeout
parameter. On the render thread it freezes the UI; on a Task thread it still
blows the requirement. So the request is ours, with a hard clock, and RAF does
what RAF is good at: beacons, ad ID, and the framework Roku certification
expects. The budget covers the **whole wrapper chain**, not each hop. A four
deep chain at 2.5s each is a ten second stall that passes a naive per-request
timeout.

The house ad is prebuffered *before* the VAST request is sent. If the request
succeeds it is discarded, costing a few hundred kilobytes of a file already on
the device. Optimising that away is how a timeout becomes a black frame.

## 4. Continue Watching: the client clock decides, and is not trusted

Keyed on `user_id + content_id`. Never on device, because that makes the row
device-local and there is then no correct way to merge afterwards.

Server receipt order is not playback order. A TV on bad wifi flushes a queued
heartbeat minutes late and it lands after a newer one from the phone. So the
deciding clock is `client_recorded_at`, captured at playback, validated rather
than believed:

- **Same device, older clock** → stale. An out-of-order retry from itself.
- **Same device, backwards position** → accepted. The viewer pressed rewind on
  the device in their hand, and blocking it makes the scrub bar snap forward.
- **Different device, older clock** → stale. The queued-retry case.
- **Different device, newer clock, position well behind** → blocked. A TV waking
  from sleep resumes from its own cached position and reports it with a fresh
  clock. That passes timestamp comparison while being exactly the wrong answer.
- **Same, but sustained past two minutes** → accepted. They did deliberately
  restart, and refusing forever is its own bug.
- **Clock skew over five minutes** → client clock discarded, server receipt time
  substituted. A TV that boots before NTP settles would otherwise win every
  conflict for that title forever.

Rejected writes still get the authoritative position in the response, and the
client seeks to it. Dropping them silently leaves the losing device convinced it
is right for the rest of the session.

**Throttling, in three places**, because each fails alone:

1. Client: 20 second heartbeat, batched, immediate flush on pause and exit.
2. Edge: rate limit, for the client bug the first defence cannot catch.
3. Write: `ProgressWriteBuffer`. A 20 second heartbeat across 50k concurrent
   viewers is 2,500 UPDATEs a second against one table, and the row locks the
   synchronizer needs for correctness start queuing behind each other. Redis
   holds the hot value; only completion, a seek, a device change, or a 120
   second age ceiling reaches Postgres.

---

## Running the tests

The two test files are the load-bearing part of this repo. They are written to
be read as specifications.

```bash
cd backend
composer install
./vendor/bin/pest
```

## Layout

```
backend/
  database/migrations/         feeds, content_mappings, contents, watch_progress
  app/Services/Syndication/    normalizer, extractors, transformers, ingestor
  app/Services/Playback/       conflict resolution, write buffer
  app/Http/Controllers/Api/    the endpoint the six clients share
  tests/Feature/               the two proofs
roku/
  components/EPG/              grid, focus handling, loader task
  components/Player/           ad state machine, VAST fetch under budget
prototype/                     the clickable portal, UI only
```

## Open questions I would want answered before Milestone 1

- Does Maestro own the linear schedule, or does the portal? The EPG's source of
  truth changes the ingest design, and the spec reads both ways in places.
- Is ad insertion client-side throughout, or is SSAI on the table for the linear
  channels? Server-side stitching removes the black frame problem entirely for
  live, and changes what Milestone 3 actually is.
- Bunny token TTL versus Roku sleep/resume. A token that expires while the
  device is asleep needs a refresh path on wake, and the spec mentions the
  requirement without naming the TTL.
