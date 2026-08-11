' =============================================================================
'  EpgLoaderTask.brs
'  Fetches the schedule and reduces it to render-thread-safe primitives.
'
'  Everything expensive about the guide happens here, on a Task thread:
'  the HTTP round trip, JSON parsing, date arithmetic, sorting, and the
'  precomputation of every value EpgGrid would otherwise have to derive during
'  a keypress.
'
'  The rule this file enforces: by the time an array reaches the render thread,
'  drawing it must require no work beyond multiplication.
' =============================================================================

sub init()
    m.top.functionName = "loadSchedule"
end sub

sub loadSchedule()
    request = CreateObject("roUrlTransfer")
    port = CreateObject("roMessagePort")

    request.setMessagePort(port)
    request.setUrl(m.top.endpoint)
    request.addHeader("Authorization", "Bearer " + m.top.accessToken)
    request.setCertificatesFile("common:/certs/ca-bundle.crt")
    request.initClientCertificates()

    ' A guide that hangs is worse than a guide that fails: the user sits on a
    ' spinner with no way back. Bounded, then fall through to cache.
    request.setTimeout(8000)

    if not request.asyncGetToString()
        m.top.result = cachedSchedule()
        return
    end if

    message = wait(8500, port)

    if type(message) <> "roUrlEvent" or message.getResponseCode() <> 200
        ' Serving a stale guide beats serving none. A schedule that is twenty
        ' minutes old is still mostly correct, and the now line makes the
        ' staleness visible rather than hidden.
        m.top.result = cachedSchedule()
        return
    end if

    payload = ParseJson(message.getString())

    if payload = invalid or payload.channels = invalid
        m.top.result = cachedSchedule()
        return
    end if

    schedule = buildSchedule(payload)

    writeCache(schedule)

    m.top.result = schedule
end sub

function buildSchedule(payload as Object) as Object
    ' The guide's epoch: midnight local, today. Every timestamp in the grid
    ' becomes an integer offset from this, so the render thread compares and
    ' multiplies integers and never touches a date object.
    epoch = startOfToday()
    nowMinutes = minutesSince(epoch, CreateObject("roDateTime"))

    channels = []

    for each rawChannel in payload.channels
        programs = []

        for each rawProgram in rawChannel.programs
            startMinutes = minutesSince(epoch, parseIso8601(rawProgram.starts_at))
            durationMinutes = rawProgram.duration_seconds \ 60

            ' A zero-width tile is unfocusable and unclickable. Providers do
            ' emit these, usually as filler entries.
            if durationMinutes < 1 then durationMinutes = 1

            programs.push({
                id: rawProgram.id,
                title: rawProgram.title,
                startMinutes: startMinutes,
                durationMinutes: durationMinutes,

                ' Precomputed rather than derived at focus time.
                isLive: nowMinutes >= startMinutes and nowMinutes < startMinutes + durationMinutes,
                isPremium: rawProgram.is_premium = true,
                rating: firstNonEmpty(rawProgram.content_rating, "NR"),
                timeLabel: clockLabel(startMinutes) + " - " + clockLabel(startMinutes + durationMinutes),

                streamUrl: rawProgram.stream_url,
                channelId: rawChannel.id
            })
        end for

        ' Sorted here so the grid's neighbour lookup can binary search. This
        ' single sort is what buys O(log n) on every subsequent keypress.
        programs = sortByStart(programs)

        channels.push({
            id: rawChannel.id,
            name: rawChannel.name,
            number: rawChannel.number,
            logoUrl: rawChannel.logo_url,
            programs: programs
        })
    end for

    return {
        channels: channels,
        nowMinutes: nowMinutes,
        generatedAt: CreateObject("roDateTime").asSeconds()
    }
end function

function sortByStart(programs as Object) as Object
    ' Insertion sort. Feeds arrive very nearly sorted already, which is the case
    ' insertion sort handles in close to linear time, and a channel holds tens
    ' of programs rather than thousands.
    for i = 1 to programs.count() - 1
        current = programs[i]
        j = i - 1

        while j >= 0 and programs[j].startMinutes > current.startMinutes
            programs[j + 1] = programs[j]
            j = j - 1
        end while

        programs[j + 1] = current
    end for

    return programs
end function

' -----------------------------------------------------------------------------
'  Cache. Written on every good fetch, read on every bad one.
' -----------------------------------------------------------------------------

sub writeCache(schedule as Object)
    registry = CreateObject("roRegistrySection", "podvision.epg")
    registry.write("schedule", FormatJson(schedule))
    registry.flush()
end sub

function cachedSchedule() as Object
    registry = CreateObject("roRegistrySection", "podvision.epg")

    if not registry.exists("schedule") then return { channels: [], nowMinutes: 0 }

    cached = ParseJson(registry.read("schedule"))
    if cached = invalid then return { channels: [], nowMinutes: 0 }

    ' isLive was computed against the fetch time, so it is wrong now. Recompute
    ' it rather than showing a stale live badge on a show that ended an hour ago.
    epoch = startOfToday()
    nowMinutes = minutesSince(epoch, CreateObject("roDateTime"))

    for each channel in cached.channels
        for each program in channel.programs
            program.isLive = nowMinutes >= program.startMinutes and nowMinutes < program.startMinutes + program.durationMinutes
        end for
    end for

    cached.nowMinutes = nowMinutes
    cached.isStale = true

    return cached
end function

' -----------------------------------------------------------------------------
'  Time helpers
' -----------------------------------------------------------------------------

function startOfToday() as Object
    date = CreateObject("roDateTime")
    date.toLocalTime()

    midnight = CreateObject("roDateTime")
    midnight.fromSeconds(date.asSeconds() - (date.getHours() * 3600) - (date.getMinutes() * 60) - date.getSeconds())

    return midnight
end function

function minutesSince(epoch as Object, moment as Object) as Integer
    return (moment.asSeconds() - epoch.asSeconds()) \ 60
end function

function parseIso8601(value as String) as Object
    date = CreateObject("roDateTime")
    date.fromISO8601String(value)

    return date
end function

function clockLabel(minutes as Integer) as String
    hours = (minutes \ 60) mod 24
    mins = minutes mod 60

    suffix = "am"
    if hours >= 12 then suffix = "pm"

    displayHours = hours mod 12
    if displayHours = 0 then displayHours = 12

    padded = mins.toStr()
    if mins < 10 then padded = "0" + padded

    return displayHours.toStr() + ":" + padded + suffix
end function

function firstNonEmpty(value as Dynamic, fallback as String) as String
    if value = invalid then return fallback
    if type(value) <> "String" and type(value) <> "roString" then return fallback
    if value = "" then return fallback

    return value
end function
