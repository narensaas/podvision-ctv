' =============================================================================
'  VastFetchTask.brs
'  The 3 second budget, enforced across the whole wrapper chain.
'
'  Why this is not just RAF: Roku_Ads() getAds() is a blocking call with no
'  timeout parameter. On a slow or unreachable ad server it returns when it
'  returns. Called from the render thread it freezes the UI; called from a Task
'  thread it still blows the 3 second requirement with nothing we can do about
'  it from outside.
'
'  So the request is ours, with a hard clock. RAF still does what RAF is good
'  at, which is firing the tracking beacons and supplying the ad framework
'  Roku's certification expects, and it is handed an already-resolved creative.
'
'  The detail that catches people: the budget is for the whole redirect chain,
'  not per hop. A four deep wrapper chain at 2.5s each is a ten second stall
'  that passes a naive per-request timeout. The clock starts once and every hop
'  gets whatever is left of it.
' =============================================================================

const MAX_WRAPPER_DEPTH = 5   ' IAB guidance. Chains deeper than this are almost
                              ' always a misconfigured ad server looping.

sub init()
    m.top.functionName = "fetch"
end sub

sub fetch()
    budget = CreateObject("roTimespan")
    budget.mark()

    timeoutMs = m.top.timeoutMs
    if timeoutMs <= 0 then timeoutMs = 3000

    url = m.top.adTagUrl
    depth = 0

    while depth < MAX_WRAPPER_DEPTH
        remaining = timeoutMs - budget.totalMilliseconds()

        ' Under 200ms left is not worth spending: the request cannot complete
        ' and the connection setup alone delays the fallback that is coming
        ' anyway. Fail early and let the house ad play.
        if remaining < 200 then
            m.top.result = { status: "timeout", pod: invalid, elapsedMs: budget.totalMilliseconds(), depth: depth }
            return
        end if

        response = request(url, remaining)

        if response.status <> "ok" then
            m.top.result = { status: response.status, pod: invalid, elapsedMs: budget.totalMilliseconds(), depth: depth }
            return
        end if

        parsed = parseVast(response.body)

        if parsed.kind = "inline" then
            if parsed.creatives.count() = 0 then
                ' A well-formed VAST document with no playable MediaFile. This is
                ' a distinct case from an error and it is common: it means the
                ' auction ran and nobody bid.
                m.top.result = { status: "empty", pod: invalid, elapsedMs: budget.totalMilliseconds(), depth: depth }
                return
            end if

            m.top.result = {
                status: "ok",
                pod: parsed.creatives,
                elapsedMs: budget.totalMilliseconds(),
                depth: depth,
                ' Passed through to RAF so the beacons fire against the real
                ' chain rather than against the creative in isolation.
                trackingEvents: parsed.trackingEvents,
                impressionUrls: parsed.impressionUrls
            }
            return
        end if

        if parsed.kind = "wrapper" and parsed.redirectUrl <> "" then
            url = parsed.redirectUrl
            depth = depth + 1
            continue while
        end if

        m.top.result = { status: "error", pod: invalid, elapsedMs: budget.totalMilliseconds(), depth: depth }
        return
    end while

    ' Ran out of hops rather than time.
    m.top.result = { status: "error", pod: invalid, elapsedMs: budget.totalMilliseconds(), depth: depth, reason: "wrapper_depth" }
end sub

' -----------------------------------------------------------------------------
'  One HTTP hop, bounded by whatever is left of the budget.
' -----------------------------------------------------------------------------

function request(url as String, remainingMs as Integer) as Object
    transfer = CreateObject("roUrlTransfer")
    port = CreateObject("roMessagePort")

    transfer.setMessagePort(port)
    transfer.setUrl(url)
    transfer.setCertificatesFile("common:/certs/ca-bundle.crt")
    transfer.initClientCertificates()
    transfer.addHeader("User-Agent", userAgent())

    ' setTimeout alone is not sufficient. It governs the socket, and a server
    ' that accepts the connection then trickles bytes stays inside it forever.
    ' The wait() below is the real ceiling.
    transfer.setTimeout(remainingMs)

    if not transfer.asyncGetToString()
        return { status: "error", body: "" }
    end if

    message = wait(remainingMs, port)

    if message = invalid
        ' wait() returned empty: the budget expired. Cancel explicitly, or the
        ' transfer keeps running on the task thread and its eventual response
        ' arrives after we have already fallen back.
        transfer.asyncCancel()

        return { status: "timeout", body: "" }
    end if

    if type(message) <> "roUrlEvent"
        return { status: "error", body: "" }
    end if

    code = message.getResponseCode()

    if code < 200 or code >= 300
        return { status: "error", body: "" }
    end if

    return { status: "ok", body: message.getString() }
end function

' -----------------------------------------------------------------------------
'  VAST parsing. Deliberately narrow.
' -----------------------------------------------------------------------------

function parseVast(body as String) as Object
    xml = CreateObject("roXMLElement")

    if not xml.parse(body)
        return { kind: "invalid", creatives: [], trackingEvents: [], impressionUrls: [], redirectUrl: "" }
    end if

    ads = xml.getNamedElementsCi("Ad")

    if ads.count() = 0
        ' An empty <VAST/> is the standard no-fill response. Not an error.
        return { kind: "inline", creatives: [], trackingEvents: [], impressionUrls: [], redirectUrl: "" }
    end if

    ad = ads[0]

    wrappers = ad.getNamedElementsCi("Wrapper")

    if wrappers.count() > 0
        redirects = wrappers[0].getNamedElementsCi("VASTAdTagURI")
        redirectUrl = ""

        if redirects.count() > 0 then redirectUrl = Trim(redirects[0].getText())

        return { kind: "wrapper", creatives: [], trackingEvents: [], impressionUrls: [], redirectUrl: redirectUrl }
    end if

    inlines = ad.getNamedElementsCi("InLine")

    if inlines.count() = 0
        return { kind: "invalid", creatives: [], trackingEvents: [], impressionUrls: [], redirectUrl: "" }
    end if

    return {
        kind: "inline",
        creatives: mediaFiles(inlines[0]),
        trackingEvents: trackingEvents(inlines[0]),
        impressionUrls: impressionUrls(inlines[0]),
        redirectUrl: ""
    }
end function

function mediaFiles(inline as Object) as Object
    best = []

    for each creative in inline.getNamedElementsCi("Creatives")
        for each item in creative.getNamedElementsCi("Creative")
            for each linear in item.getNamedElementsCi("Linear")
                duration = durationSeconds(linear)

                for each container in linear.getNamedElementsCi("MediaFiles")
                    for each file in container.getNamedElementsCi("MediaFile")
                        attrs = file.getAttributes()
                        mimeType = LCase(firstAttr(attrs, "type"))

                        ' Roku plays mp4 and HLS. A VPAID or Flash creative in
                        ' the pod is not an error to report, it is simply not a
                        ' candidate, and treating it as a failure would send
                        ' perfectly fillable breaks to the house ad.
                        if mimeType <> "video/mp4" and mimeType <> "application/x-mpegurl" and mimeType <> "application/vnd.apple.mpegurl" then
                            continue for
                        end if

                        best.push({
                            url: Trim(file.getText()),
                            bitrate: firstAttr(attrs, "bitrate").toInt(),
                            width: firstAttr(attrs, "width").toInt(),
                            durationSeconds: duration,
                            isHouseAd: false
                        })
                    end for
                end for
            end for
        end for
    end for

    return sortByBitrateDescending(best)
end function

function sortByBitrateDescending(files as Object) as Object
    ' Highest bitrate first, then let ABR sort itself out. Picking the lowest to
    ' be safe produces a visibly soft ad against sharp content, which viewers
    ' read as the app being broken rather than the ad being cheap.
    for i = 1 to files.count() - 1
        current = files[i]
        j = i - 1

        while j >= 0 and files[j].bitrate < current.bitrate
            files[j + 1] = files[j]
            j = j - 1
        end while

        files[j + 1] = current
    end for

    return files
end function

function durationSeconds(linear as Object) as Integer
    nodes = linear.getNamedElementsCi("Duration")

    if nodes.count() = 0 then return 0

    ' HH:MM:SS(.mmm)
    parts = Trim(nodes[0].getText()).split(":")
    seconds = 0

    for each part in parts
        seconds = seconds * 60 + part.toInt()
    end for

    return seconds
end function

function trackingEvents(inline as Object) as Object
    events = []

    for each creative in inline.getNamedElementsCi("Creatives")
        for each item in creative.getNamedElementsCi("Creative")
            for each linear in item.getNamedElementsCi("Linear")
                for each container in linear.getNamedElementsCi("TrackingEvents")
                    for each tracking in container.getNamedElementsCi("Tracking")
                        events.push({
                            event: firstAttr(tracking.getAttributes(), "event"),
                            url: Trim(tracking.getText())
                        })
                    end for
                end for
            end for
        end for
    end for

    return events
end function

function impressionUrls(inline as Object) as Object
    urls = []

    for each node in inline.getNamedElementsCi("Impression")
        urls.push(Trim(node.getText()))
    end for

    return urls
end function

function firstAttr(attrs as Object, name as String) as String
    if attrs = invalid then return ""

    for each key in attrs
        if LCase(key) = LCase(name) then return attrs[key]
    end for

    return ""
end function

function userAgent() as String
    device = CreateObject("roDeviceInfo")

    ' Ad servers segment on this and some refuse to fill an unrecognised UA.
    return "Roku/DVP-" + device.getVersion() + " (" + device.getModel() + ")"
end function
