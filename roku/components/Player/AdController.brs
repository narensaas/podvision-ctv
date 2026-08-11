' =============================================================================
'  AdController.brs
'  Ad break state machine. Two Video nodes, no teardown, no black frames.
'
'  THE COMPONENT, since that is the specific question:
'
'    Two SceneGraph `Video` nodes, both created once at init and both parented
'    for the lifetime of the player. Not one node re-pointed at a new content
'    node, and never a node created at break time.
'
'    The second node is held at `control = "prebuffer"`. That is the field that
'    makes this work: prebuffer fills the ad's buffer without starting playback
'    and without taking the decoder, so at the break the ad is already resident
'    and the swap costs a visibility flip plus a `control = "play"` instead of a
'    manifest fetch, a segment download, and a decoder init.
'
'  WHY NOT ONE NODE: setting `content` on a playing Video node tears down the
'  decoder and rebuilds it. That teardown is the black frame. It is not a
'  buffering problem and no amount of preloading into the same node fixes it,
'  because the node cannot hold two decoders.
'
'  WHY RAF ANYWAY: Roku channel certification expects the Roku Advertising
'  Framework for ad-supported channels, and RAF owns the tracking beacons and
'  the ad ID plumbing. So RAF parses and reports. It does not own the timing:
'  its getAds() is a blocking call with no timeout parameter, so it runs on a
'  Task thread behind our own 3 second budget. That split is the whole design.
' =============================================================================

' --- states ------------------------------------------------------------------
' Kept as strings rather than integers purely so a log line is readable at 2am.
const STATE_IDLE            = "idle"
const STATE_CONTENT         = "content"          ' content playing, no break near
const STATE_PREFETCHING     = "prefetching"      ' VAST in flight, content still playing
const STATE_ARMED           = "armed"            ' ad prebuffered, waiting for the cue
const STATE_AD_PLAYING      = "ad"
const STATE_RESUMING        = "resuming"

' The hard budget from the spec. Measured from the moment the task starts, not
' from the moment the socket opens, because DNS is part of what makes a slow ad
' server slow.
const VAST_TIMEOUT_MS = 3000

' How far ahead of a cue point to start fetching. Chosen so that even a request
' that burns the entire 3 second budget and falls back to a house ad still has
' the house ad prebuffered before the cue arrives.
const PREFETCH_LEAD_SECONDS = 12

sub init()
    m.contentVideo = m.top.findNode("contentVideo")
    m.adVideo      = m.top.findNode("adVideo")
    m.scrim        = m.top.findNode("scrim")

    m.vastTask = m.top.findNode("vastFetchTask")
    m.vastTask.observeField("result", "onVastResult")

    ' Position observation is throttled by notificationInterval rather than
    ' observed raw. Raw position fires several times a second and every fire
    ' crosses to the render thread.
    m.contentVideo.notificationInterval = 1
    m.contentVideo.observeField("position", "onContentPosition")
    m.contentVideo.observeField("state", "onContentState")

    m.adVideo.observeField("state", "onAdState")
    m.adVideo.observeField("position", "onAdPosition")

    m.state = STATE_IDLE

    m.cuePoints = []          ' seconds into content, ascending
    m.nextCueIndex = 0
    m.pendingPod = invalid
    m.resumePosition = 0

    ' The house ad is bundled in the package, not fetched. An ad fallback that
    ' depends on the network is not a fallback, because the case it exists for
    ' is the network failing.
    m.houseAd = {
        url: "pkg:/media/house/podvision-house-30s.mp4",
        durationSeconds: 30,
        isHouseAd: true
    }
end sub

' -----------------------------------------------------------------------------
'  Content lifecycle
' -----------------------------------------------------------------------------

sub playContent(contentNode as Object, cuePoints as Object, startPosition = 0 as Integer)
    m.cuePoints = cuePoints
    m.nextCueIndex = 0
    m.resumePosition = startPosition

    ' Skip cue points already behind the resume position. Someone returning to
    ' minute 40 via Continue Watching must not be served the pre-roll and the
    ' three mid-rolls they already sat through.
    while m.nextCueIndex < m.cuePoints.count() and m.cuePoints[m.nextCueIndex] <= startPosition
        m.nextCueIndex = m.nextCueIndex + 1
    end while

    m.contentVideo.content = contentNode
    m.contentVideo.seek = startPosition
    m.contentVideo.control = "play"

    m.contentVideo.visible = true
    m.adVideo.visible = false

    transitionTo(STATE_CONTENT)
end sub

sub onContentPosition()
    if m.state <> STATE_CONTENT then return
    if m.nextCueIndex >= m.cuePoints.count() then return

    position = m.contentVideo.position
    cue = m.cuePoints[m.nextCueIndex]

    ' Arm the fetch early. Everything below this line happens while the viewer
    ' is still watching the show and is unaware any of it is occurring.
    if position >= cue - PREFETCH_LEAD_SECONDS then
        beginPrefetch(cue)
    end if
end sub

' -----------------------------------------------------------------------------
'  PREFETCHING. VAST request under a hard timer, off the render thread.
' -----------------------------------------------------------------------------

sub beginPrefetch(cueSeconds as Integer)
    transitionTo(STATE_PREFETCHING)

    ' Prebuffer the house ad immediately, before the VAST request is even sent.
    ' If the request succeeds we throw this away, which costs a few hundred
    ' kilobytes of a file already on the device. If it fails we are already
    ' armed. Optimising this away is how a timeout turns into a black frame.
    armAd(m.houseAd)

    m.vastTask.control = "stop"
    m.vastTask.timeoutMs = VAST_TIMEOUT_MS
    m.vastTask.adTagUrl = buildAdTagUrl(cueSeconds)
    m.vastTask.control = "run"
end sub

sub onVastResult()
    result = m.vastTask.result
    if result = invalid then return
    if m.state <> STATE_PREFETCHING then return

    ' Four failure modes, one behaviour. The distinction matters for reporting,
    ' never for playback: the viewer sees an ad either way.
    '   result.status = "ok" | "timeout" | "empty" | "error"
    if result.status <> "ok" or result.pod = invalid or result.pod.count() = 0 then
        m.top.adEvent = { type: "fallback", reason: result.status, cue: result.cue }
        ' House ad is already armed from beginPrefetch. Nothing to do.
        transitionTo(STATE_ARMED)
        return
    end if

    m.top.adEvent = { type: "filled", creatives: result.pod.count(), cue: result.cue }

    ' Swap the armed creative from house to the real one. There is time: this is
    ' still PREFETCH_LEAD_SECONDS before the cue.
    armAd(result.pod[0])
    m.pendingPod = result.pod

    transitionTo(STATE_ARMED)
end sub

' -----------------------------------------------------------------------------
'  ARMED. Buffer filled, decoder not taken.
' -----------------------------------------------------------------------------

sub armAd(creative as Object)
    adContent = CreateObject("roSGNode", "ContentNode")
    adContent.url = creative.url
    adContent.streamFormat = streamFormatFor(creative.url)
    adContent.title = "Advertisement"

    m.adVideo.content = adContent

    ' The line the whole design rests on. Not "play", which would take the
    ' decoder away from the content that is still on screen, and not leaving it
    ' idle, which would mean fetching the manifest at the cue.
    m.adVideo.control = "prebuffer"

    m.armedCreative = creative
end sub

sub onContentState()
    state = m.contentVideo.state

    if state = "finished" then
        ' Post-roll, if the last cue sits at or past duration.
        m.top.playbackComplete = true
        transitionTo(STATE_IDLE)
        return
    end if

    if state = "error" then
        ' A dead stream must surface as an overlay with a retry, not as a frozen
        ' last frame. The error path is the one users actually report.
        m.top.playbackError = {
            code: m.contentVideo.errorCode,
            message: m.contentVideo.errorMsg
        }
    end if
end sub

' -----------------------------------------------------------------------------
'  THE SWAP. This is the part that has to not blink.
' -----------------------------------------------------------------------------

sub enterAdBreak()
    if m.state <> STATE_ARMED then
        ' Cue reached while the VAST request is still in flight. Do not wait:
        ' waiting is a stall on screen. The house ad has been armed since
        ' prefetch began, so play that and let the late response be discarded.
        m.top.adEvent = { type: "fallback", reason: "not_ready" }
    end if

    m.resumePosition = m.contentVideo.position

    ' Order matters and this is the whole trick.
    '
    ' 1. Ad node visible FIRST, while content is still decoding underneath it.
    '    Reversing 1 and 2 exposes whatever is behind the video plane for a
    '    frame, which is the black flash people are actually complaining about.
    m.adVideo.visible = true

    ' 2. Start the ad. Its buffer is already full from prebuffer, so this is a
    '    decoder handoff rather than a fetch.
    m.adVideo.control = "play"

    ' 3. Only now pause content. Pause, never stop: stop releases the decoder
    '    and the position, and re-acquiring both on resume is a second black
    '    frame at the other end of the break.
    m.contentVideo.control = "pause"

    ' 4. Content node hidden last, once the ad is demonstrably on screen.
    m.contentVideo.visible = false

    transitionTo(STATE_AD_PLAYING)
end sub

sub onAdPosition()
    if m.state <> STATE_AD_PLAYING then return

    ' Quartile beacons go through RAF and are fired on a Task thread. A tracking
    ' endpoint that takes four seconds to answer must never be able to hold up
    ' a frame, which is exactly what firing these inline would do.
    m.top.trackingEvent = {
        position: m.adVideo.position,
        duration: m.adVideo.duration,
        creative: m.armedCreative
    }
end sub

sub onAdState()
    state = m.adVideo.state

    if state = "finished" then
        resumeContent()
        return
    end if

    if state = "error" then
        ' Even the ad failing cannot be allowed to strand the viewer. Straight
        ' back to content, break abandoned, reported as unfilled.
        m.top.adEvent = { type: "error", code: m.adVideo.errorCode }
        resumeContent()
    end if
end sub

sub resumeContent()
    transitionTo(STATE_RESUMING)

    ' Same ordering discipline, mirrored.
    m.contentVideo.visible = true
    m.contentVideo.control = "resume"

    m.adVideo.control = "stop"
    m.adVideo.visible = false

    ' The content decoder was paused, not released, so this resumes from the
    ' held position. The seek is a guard for the case where the platform did
    ' reclaim the decoder under memory pressure, which does happen on the
    ' 512MB sticks and is invisible until someone tests on one.
    if abs(m.contentVideo.position - m.resumePosition) > 2 then
        m.contentVideo.seek = m.resumePosition
    end if

    m.nextCueIndex = m.nextCueIndex + 1
    m.pendingPod = invalid

    transitionTo(STATE_CONTENT)
end sub

' -----------------------------------------------------------------------------
'  Trick play during a break
' -----------------------------------------------------------------------------

function onKeyEvent(key as String, press as Boolean) as Boolean
    if not press then return false

    if m.state = STATE_AD_PLAYING then
        ' Ads are not seekable and not skippable. Swallow transport keys rather
        ' than letting them reach the Video node, where they would seek inside
        ' the creative and break the quartile sequence.
        if key = "fastforward" or key = "rewind" or key = "play" then return true

        ' Back during an ad exits playback entirely. Blocking it traps people.
        if key = "back" then return false
    end if

    return false
end function

' -----------------------------------------------------------------------------
'  Helpers
' -----------------------------------------------------------------------------

sub transitionTo(next as String)
    ' Single funnel so a state change is one grep away in a device log.
    m.top.stateChanged = { from: m.state, to: next }
    m.state = next
end sub

function streamFormatFor(url as String) as String
    lower = LCase(url)

    if Instr(1, lower, ".m3u8") > 0 then return "hls"
    if Instr(1, lower, ".mpd") > 0 then return "dash"

    return "mp4"
end function

function buildAdTagUrl(cueSeconds as Integer) as String
    ' Macros GAM expects. Passing a real cachebuster matters: without it the ad
    ' server dedupes and a viewer gets the same creative every break.
    device = CreateObject("roDeviceInfo")

    return m.top.adTagTemplate +
        "&correlator=" + CreateObject("roDateTime").asSeconds().toStr() +
        "&rdid=" + device.getRIDA() +
        "&is_lat=" + (device.isRIDADisabled() ? "1" : "0") +
        "&idtype=rida" +
        "&pod=" + cueSeconds.toStr() +
        "&url=" + m.top.contentUrlForReporting
end function

function abs(value as Integer) as Integer
    if value < 0 then return -value

    return value
end function
