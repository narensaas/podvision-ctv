' =============================================================================
'  EpgGrid.brs
'  Live Guide time grid: D-pad focus handling and row recycling.
'
'  Two constraints drive every decision in this file.
'
'  1. onKeyEvent runs on the render thread. Whatever happens in here happens
'     between one frame and the next. Allocate a node, parse a date, or walk a
'     900 element array in here and the guide visibly stutters on a Roku Express.
'     So onKeyEvent does arithmetic and array reads. Nothing else.
'
'  2. A 60 channel guide across a 6 hour window is roughly 2,000 program nodes.
'     Creating them is a multi-second stall and holding them is an out-of-memory
'     crash on a 512MB stick. So the grid owns a fixed pool of about 90 tiles
'     and re-points them as the window moves.
' =============================================================================

sub init()
    ' Every node reference this file will ever need, resolved once. findNode is
    ' a tree walk; calling it inside onKeyEvent is a classic guide-stutter bug.
    m.rowsContainer = m.top.findNode("rowsContainer")
    m.channelColumn = m.top.findNode("channelColumn")
    m.focusRing     = m.top.findNode("focusRing")
    m.nowLine       = m.top.findNode("nowLine")
    m.detailTitle   = m.top.findNode("detailTitle")
    m.detailMeta    = m.top.findNode("detailMeta")

    ' Layout constants. PIXELS_PER_MINUTE is the scale the whole grid is built
    ' on: a program's width and x offset are both derived from it, which is what
    ' lets a 22 minute show and a 3 hour movie share one coordinate system.
    m.PIXELS_PER_MINUTE = 8
    m.ROW_HEIGHT        = 96
    m.ROW_GAP           = 4
    m.VISIBLE_ROWS      = 7      ' what fits on a 1080p safe area
    m.ROW_BUFFER        = 2      ' one above, one below, so a scroll is never a create
    m.TILES_PER_ROW     = 12     ' widest realistic 6 hour window at 30 min blocks

    ' Logical cursor. Deliberately plain integers: this is read and written on
    ' every keypress and anything richer means allocation on the render thread.
    m.focusRow = 0               ' index into m.channels
    m.focusCol = 0               ' index into m.channels[focusRow].programs

    ' The cursor's time position, held across vertical moves. Without this,
    ' pressing down from a 3 hour movie lands on whatever happens to be index 0
    ' in the next channel, which throws the user back to 6am. Holding the anchor
    ' is what makes vertical navigation feel like a real guide.
    m.anchorMinutes = 0

    ' Index of the top rendered channel. The pool renders rows
    ' [m.windowTop, m.windowTop + VISIBLE_ROWS + ROW_BUFFER).
    m.windowTop = 0

    ' Left edge of the visible time window, in minutes since the guide's epoch.
    m.windowStartMinutes = 0

    m.channels = []
    m.rowPool = []
    m.poolBuilt = false

    ' Key repeat coalescing. Holding down on a remote fires faster than the
    ' render thread can lay out rows. The cursor moves immediately so input
    ' stays responsive, but the expensive redraw is deferred until the user
    ' stops moving. This is the single biggest perceived-performance win on
    ' older hardware.
    m.repaintTimer = m.top.findNode("repaintTimer")
    m.repaintTimer.observeField("fire", "onRepaintDue")
    m.repaintPending = false

    m.top.observeField("channels", "onChannelsSet")
    m.top.observeField("focusedProgram", "onFocusedProgramChanged")

    m.top.setFocus(true)
end sub

' -----------------------------------------------------------------------------
'  Data arrival
' -----------------------------------------------------------------------------

sub onChannelsSet()
    ' m.top.channels is built off-thread by EpgLoaderTask, which has already
    ' converted every timestamp into integer minutes and precomputed each
    ' program's neighbour indices. Nothing in this file parses a date, because
    ' date parsing on the render thread is what turns a guide into a slideshow.
    m.channels = m.top.channels

    if m.channels.count() = 0 then
        m.top.findNode("emptyState").visible = true
        return
    end if

    m.top.findNode("emptyState").visible = false

    if not m.poolBuilt then buildPool()

    m.windowStartMinutes = m.top.windowStartMinutes
    m.anchorMinutes = m.top.nowMinutes

    ' Open on what is actually playing rather than at the start of the day.
    m.focusRow = 0
    m.focusCol = programIndexAtMinute(0, m.anchorMinutes)

    renderWindow()
    renderFocus()
end sub

' -----------------------------------------------------------------------------
'  Pool construction. Runs exactly once.
' -----------------------------------------------------------------------------

sub buildPool()
    ' The only place in the guide that calls CreateObject. Every tile the user
    ' will ever see is allocated here and then reused forever.
    poolRows = m.VISIBLE_ROWS + m.ROW_BUFFER

    for rowIndex = 0 to poolRows - 1
        row = CreateObject("roSGNode", "Group")
        row.id = "epgRow" + rowIndex.toStr()
        row.translation = [0, rowIndex * (m.ROW_HEIGHT + m.ROW_GAP)]

        tiles = []

        for tileIndex = 0 to m.TILES_PER_ROW - 1
            tile = CreateObject("roSGNode", "EpgTile")
            tile.visible = false
            row.appendChild(tile)
            tiles.push(tile)
        end for

        m.rowsContainer.appendChild(row)
        m.rowPool.push({ node: row, tiles: tiles, boundChannel: -1 })
    end for

    m.poolBuilt = true
end sub

' -----------------------------------------------------------------------------
'  onKeyEvent. Arithmetic and array reads only.
' -----------------------------------------------------------------------------

function onKeyEvent(key as String, press as Boolean) as Boolean
    ' Key release is ignored. Acting on both edges double-fires every move.
    if not press then return false

    if key = "up" then
        return moveVertical(-1)
    else if key = "down" then
        return moveVertical(1)
    else if key = "left" then
        return moveHorizontal(-1)
    else if key = "right" then
        return moveHorizontal(1)
    else if key = "OK" then
        return selectFocused()
    else if key = "fastforward" then
        ' Jump the window forward 90 minutes. Browsing tonight's lineup one
        ' 30 minute block at a time is what makes people abandon a guide.
        return jumpWindow(90)
    else if key = "rewind" then
        return jumpWindow(-90)
    else if key = "back" then
        ' Not handled here on purpose. Returning false lets it bubble to the
        ' scene, which owns the back stack. Swallowing back inside a component
        ' is how you strand a user in the guide.
        return false
    end if

    return false
end function

' -----------------------------------------------------------------------------
'  Vertical movement: change channel, keep your place in time.
' -----------------------------------------------------------------------------

function moveVertical(delta as Integer) as Boolean
    target = m.focusRow + delta

    ' Hard stop at the ends. Wrapping a 60 channel guide from channel 60 back to
    ' channel 1 on a single press is disorienting, so the guide does not wrap.
    if target < 0 or target >= m.channels.count() then return true

    m.focusRow = target

    ' The neighbour lookup. Not "index + 1": the program occupying the same
    ' minute in the new channel, which is almost never the same index.
    m.focusCol = programIndexAtMinute(target, m.anchorMinutes)

    ' Scroll only when the cursor would leave the visible band, so most vertical
    ' presses move the focus ring and touch no layout at all.
    if target < m.windowTop then
        m.windowTop = target
        scheduleRepaint()
    else if target >= m.windowTop + m.VISIBLE_ROWS then
        m.windowTop = target - m.VISIBLE_ROWS + 1
        scheduleRepaint()
    end if

    renderFocus()

    return true
end function

' -----------------------------------------------------------------------------
'  Horizontal movement: move through time within a channel.
' -----------------------------------------------------------------------------

function moveHorizontal(delta as Integer) as Boolean
    programs = m.channels[m.focusRow].programs
    target = m.focusCol + delta

    if target < 0 or target >= programs.count() then return true

    m.focusCol = target

    ' Moving horizontally redefines where you are in time, so the anchor is
    ' rewritten here. Anchoring to the start rather than the midpoint means a
    ' subsequent vertical move lands on whatever is airing when this show began,
    ' which is what a viewer expects.
    m.anchorMinutes = programs[target].startMinutes

    ' Pan the window when the cursor reaches either edge.
    program = programs[target]
    windowEndMinutes = m.windowStartMinutes + windowWidthMinutes()

    if program.startMinutes < m.windowStartMinutes then
        m.windowStartMinutes = program.startMinutes
        scheduleRepaint()
    else if program.startMinutes + program.durationMinutes > windowEndMinutes then
        m.windowStartMinutes = program.startMinutes + program.durationMinutes - windowWidthMinutes()
        scheduleRepaint()
    end if

    renderFocus()

    return true
end function

function jumpWindow(deltaMinutes as Integer) as Boolean
    m.windowStartMinutes = m.windowStartMinutes + deltaMinutes
    if m.windowStartMinutes < 0 then m.windowStartMinutes = 0

    m.anchorMinutes = m.anchorMinutes + deltaMinutes
    m.focusCol = programIndexAtMinute(m.focusRow, m.anchorMinutes)

    scheduleRepaint()
    renderFocus()

    return true
end function

' -----------------------------------------------------------------------------
'  Neighbour resolution. Binary search, not a scan.
' -----------------------------------------------------------------------------

function programIndexAtMinute(rowIndex as Integer, minute as Integer) as Integer
    ' Programs are sorted by start time in the loader task, which is what makes
    ' this O(log n). A linear scan is fine for one press and not fine when a
    ' user holds down through 60 channels: that is 60 scans inside one second,
    ' on the render thread, and it is exactly what makes cheap Rokus drop input.
    programs = m.channels[rowIndex].programs
    count = programs.count()

    if count = 0 then return 0

    low = 0
    high = count - 1
    best = 0

    while low <= high
        mid = (low + high) \ 2
        program = programs[mid]

        if minute < program.startMinutes then
            high = mid - 1
        else if minute >= program.startMinutes + program.durationMinutes then
            best = mid
            low = mid + 1
        else
            return mid
        end if
    end while

    ' Gaps happen: a channel goes off air, or a provider's schedule has holes.
    ' Land on the last program that started before this minute rather than
    ' refusing to move, because refusing to move reads as a broken remote.
    return best
end function

' -----------------------------------------------------------------------------
'  Rendering
' -----------------------------------------------------------------------------

sub scheduleRepaint()
    ' Coalesce. Ten presses while the user holds down produce one layout pass.
    if m.repaintPending then return

    m.repaintPending = true
    m.repaintTimer.control = "start"
end sub

sub onRepaintDue()
    m.repaintPending = false
    renderWindow()
    renderFocus()
end sub

sub renderWindow()
    ' Re-point the pool. No node is created or destroyed here, only rebound,
    ' which is why scrolling costs the same at channel 60 as at channel 1.
    for poolIndex = 0 to m.rowPool.count() - 1
        slot = m.rowPool[poolIndex]
        channelIndex = m.windowTop + poolIndex

        if channelIndex >= m.channels.count() then
            slot.node.visible = false
            continue for
        end if

        slot.node.visible = true
        slot.node.translation = [0, poolIndex * (m.ROW_HEIGHT + m.ROW_GAP)]

        bindRow(slot, channelIndex)
    end for

    m.channelColumn.content = channelHeadings()
    positionNowLine()
end sub

sub bindRow(slot as Object, channelIndex as Integer)
    programs = m.channels[channelIndex].programs
    windowEnd = m.windowStartMinutes + windowWidthMinutes()

    ' Start from the first program touching the window rather than index 0, so
    ' a channel with 400 programs still only walks the dozen on screen.
    firstVisible = programIndexAtMinute(channelIndex, m.windowStartMinutes)
    tileIndex = 0

    for programIndex = firstVisible to programs.count() - 1
        if tileIndex >= m.TILES_PER_ROW then exit for

        program = programs[programIndex]
        if program.startMinutes >= windowEnd then exit for

        tile = slot.tiles[tileIndex]

        ' Clip to the window edge so a show that began before the window still
        ' renders a correctly sized partial block instead of hanging off-screen.
        visibleStart = program.startMinutes
        if visibleStart < m.windowStartMinutes then visibleStart = m.windowStartMinutes

        visibleEnd = program.startMinutes + program.durationMinutes
        if visibleEnd > windowEnd then visibleEnd = windowEnd

        ' One batched write. Setting fields individually round-trips to the
        ' render thread per field; update() sends them as a single transaction.
        tile.update({
            translation: [(visibleStart - m.windowStartMinutes) * m.PIXELS_PER_MINUTE, 0],
            width: (visibleEnd - visibleStart) * m.PIXELS_PER_MINUTE - m.ROW_GAP,
            height: m.ROW_HEIGHT,
            title: program.title,
            isLive: program.isLive,
            isPremium: program.isPremium,
            visible: true
        }, true)

        tileIndex = tileIndex + 1
    end for

    ' Hide the tail of the pool rather than removing it.
    while tileIndex < m.TILES_PER_ROW
        slot.tiles[tileIndex].visible = false
        tileIndex = tileIndex + 1
    end while

    slot.boundChannel = channelIndex
end sub

sub renderFocus()
    ' A single focus ring is moved over the grid. The alternative, calling
    ' setFocus on the tile itself, hands SceneGraph's focus traversal a tree of
    ' 90 live nodes and it re-evaluates the chain on every press. One moving
    ' rectangle is O(1) and looks identical.
    programs = m.channels[m.focusRow].programs
    if programs.count() = 0 then return

    program = programs[m.focusCol]

    visibleStart = program.startMinutes
    if visibleStart < m.windowStartMinutes then visibleStart = m.windowStartMinutes

    visibleEnd = program.startMinutes + program.durationMinutes
    windowEnd = m.windowStartMinutes + windowWidthMinutes()
    if visibleEnd > windowEnd then visibleEnd = windowEnd

    rowOffset = m.focusRow - m.windowTop

    m.focusRing.update({
        translation: [
            (visibleStart - m.windowStartMinutes) * m.PIXELS_PER_MINUTE,
            rowOffset * (m.ROW_HEIGHT + m.ROW_GAP)
        ],
        width: (visibleEnd - visibleStart) * m.PIXELS_PER_MINUTE - m.ROW_GAP,
        height: m.ROW_HEIGHT,
        visible: true
    }, true)

    ' Detail panel. Reading straight from the already-loaded array, no fetch.
    ' Fetching synopsis on focus change is what makes a guide feel laggy even
    ' when the grid itself is fast.
    m.detailTitle.text = program.title
    m.detailMeta.text = program.timeLabel + "  " + program.rating

    m.top.focusedProgram = program
end sub

sub positionNowLine()
    offset = (m.top.nowMinutes - m.windowStartMinutes) * m.PIXELS_PER_MINUTE

    ' Hidden rather than clamped when it falls outside the window. A now line
    ' pinned to the left edge while the user browses tomorrow is a lie.
    inWindow = m.top.nowMinutes >= m.windowStartMinutes and m.top.nowMinutes <= m.windowStartMinutes + windowWidthMinutes()

    m.nowLine.update({
        translation: [offset, 0],
        visible: inWindow
    }, true)
end sub

' -----------------------------------------------------------------------------
'  Selection
' -----------------------------------------------------------------------------

function selectFocused() as Boolean
    programs = m.channels[m.focusRow].programs
    if programs.count() = 0 then return true

    program = programs[m.focusCol]

    ' Future programs are not playable. Setting a reminder is the correct
    ' affordance; tuning to a stream that does not exist yet is a black screen.
    if not program.isLive then
        m.top.reminderRequest = program
        return true
    end if

    m.top.playRequest = program

    return true
end function

function windowWidthMinutes() as Integer
    return m.top.gridWidth \ m.PIXELS_PER_MINUTE
end function

sub onFocusedProgramChanged()
    ' Left as the single hook the Scene observes, so the guide never needs to
    ' know what else is on screen.
end sub
