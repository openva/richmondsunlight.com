/* The site's own small widgets, loaded on every page: the header's date, sortable tables,
   tooltips, tabs, and the slide-out tab. (They replace jQuery UI, qtip2, sorttable, and
   jquery.tabSlideOut; see docs/outdated.md.) */

// Set the date in the menu bar, e.g. "Wednesday, December 02, 2026".
$(function() {
    $("#date").text(new Date().toLocaleDateString("en-US", {
        weekday: "long", month: "long", day: "2-digit", year: "numeric"
    }));
});


/* Sortable tables: a table with the class "sortable" sorts by a column when its heading is
   clicked, and the other way when it's clicked again. A cell's data-sort-value, if it has one,
   is sorted by instead of its text. Rows with the class "sortbottom" stay at the bottom. */
function makeSortable(table) {
    var headRow = table.tHead ? table.tHead.rows[0] : table.rows[0];
    if (!headRow || !table.tBodies.length) {
        return;
    }
    var body = table.tBodies[0];

    function value(row, column) {
        var cell = row.cells[column];
        if (!cell) {
            return "";
        }
        var key = cell.getAttribute("data-sort-value");
        return (key !== null ? key : cell.textContent).trim();
    }

    // A number, if the text is one (allowing for $, commas, and %), or else null.
    function number(text) {
        var stripped = text.replace(/[$,%\s]/g, "");
        return stripped !== "" && !isNaN(stripped) ? parseFloat(stripped) : null;
    }

    function sort(column, $link) {
        var rows = Array.prototype.slice.call(body.rows);
        var bottom = rows.filter(function(row) { return /\bsortbottom\b/.test(row.className); });
        rows = rows.filter(function(row) { return bottom.indexOf(row) === -1; });

        var values = rows.map(function(row) { return value(row, column); });
        var numeric = values.every(function(v) { return v === "" || number(v) !== null; });
        var ascending = $link.attr("data-sort-direction") !== "ascending";

        var order = rows.map(function(row, i) { return i; });
        order.sort(function(a, b) {
            var result;
            if (numeric) {
                result = (number(values[a]) || 0) - (number(values[b]) || 0);
            } else {
                result = values[a].localeCompare(values[b], "en", { sensitivity: "base", numeric: true });
            }
            return (ascending ? result : -result) || a - b;
        });
        order.forEach(function(i) { body.appendChild(rows[i]); });
        bottom.forEach(function(row) { body.appendChild(row); });

        // Show the direction on this column's heading, and on no other.
        $(headRow).find("a.sortheader").removeAttr("data-sort-direction")
            .find(".sortarrow").html("&nbsp;&nbsp;&nbsp;");
        $(headRow).children().removeAttr("aria-sort");
        $link.attr("data-sort-direction", ascending ? "ascending" : "descending")
            .find(".sortarrow").html(ascending ? "&nbsp;&nbsp;&darr;" : "&nbsp;&nbsp;&uarr;");
        $link.parent().attr("aria-sort", ascending ? "ascending" : "descending");
    }

    $(headRow.cells).each(function(column) {
        var $cell = $(this);
        // A column without a heading (one of buttons, say) isn't sorted: a link needs a name.
        if ($.trim($cell.text()) === "") {
            return;
        }
        var $link = $('<a href="#" class="sortheader"></a>')
            .text($cell.text())
            .append('<span class="sortarrow">&nbsp;&nbsp;&nbsp;</span>')
            .on("click", function(e) {
                e.preventDefault();
                sort(column, $link);
            });
        $cell.empty().append($link);
    });
}

$(function() {
    $("table.sortable").each(function() { makeSortable(this); });
});


/* Tooltips: a box beside an element, shown while the mouse is over the element (or, with
   show: "click", when it's tapped), and hidden soon after the mouse leaves both, or something
   else is clicked, or Escape is pressed.

   The first time it's shown, options.load(set) is called, to call set(html) with the content.

   options.placement is "top" (the default), above the element, or "bottom", below it. Either
   moves to the other side if there isn't room. options.theme is "light" (the default) or
   "dark". */
function tooltip(target, options) {
    var $target = $(target);
    var placement = options.placement || "top";
    var showOn = options.show || "hover";
    var $tip = null;
    var loaded = false;
    var hideTimer = null;

    // What to put the tooltip beside: the element, or, if it has no size (like a link around a
    // floated image), whatever inside it does.
    function anchor() {
        var el = $target[0];
        if (!el.getBoundingClientRect().width) {
            var sized = $target.find("*").filter(function() {
                return this.getBoundingClientRect().width > 0;
            })[0];
            if (sized) {
                return sized;
            }
        }
        return el;
    }

    function build() {
        tooltip.count = (tooltip.count || 0) + 1;
        $tip = $('<div class="tooltip" role="tooltip"><div class="tooltip-content"></div></div>')
            .attr("id", "tooltip-" + tooltip.count)
            .addClass("tooltip-" + (options.theme || "light"))
            .appendTo(document.body);
        $target.attr("aria-describedby", $tip.attr("id"));
        if (showOn === "hover") {
            $tip.on("mouseenter", cancelHide).on("mouseleave", scheduleHide);
        }
    }

    function set(html) {
        $tip.children(".tooltip-content").html(html);
        if ($tip.hasClass("tooltip-open")) {
            position();
        }
    }

    function position() {
        var rect = anchor().getBoundingClientRect();
        var tipWidth = $tip.outerWidth();
        var tipHeight = $tip.outerHeight();
        var gap = 10;
        var viewport = document.documentElement.clientWidth;

        // Above or below, whichever was asked for, unless there's no room for it there.
        var below = placement === "bottom";
        if (!below && rect.top - tipHeight - gap < 0) {
            below = true;
        } else if (below && rect.bottom + tipHeight + gap > window.innerHeight && rect.top - tipHeight - gap >= 0) {
            below = false;
        }

        // Centered on the element, but kept within the window.
        var center = rect.left + rect.width / 2;
        var left = Math.max(5, Math.min(center - tipWidth / 2, viewport - tipWidth - 5));
        var top = below ? rect.bottom + gap : rect.top - tipHeight - gap;

        $tip.toggleClass("tooltip-below", below).css({
            left: left + window.scrollX,
            top: top + window.scrollY,
            "--arrow-left": Math.max(10, Math.min(center - left, tipWidth - 10)) + "px"
        });
    }

    function show() {
        cancelHide();
        if (!$tip) {
            build();
        }
        if (!loaded) {
            loaded = true;
            set(options.loading || "Loading .&thinsp;.&thinsp;.");
            options.load(set);
        }
        tooltip.hideAll($tip);
        $tip.addClass("tooltip-open");
        position();
    }

    function hide() {
        if ($tip) {
            $tip.removeClass("tooltip-open");
        }
    }

    function scheduleHide() {
        cancelHide();
        hideTimer = setTimeout(hide, options.delay || 100);
    }

    function cancelHide() {
        clearTimeout(hideTimer);
    }

    if (showOn === "hover") {
        $target.on("mouseenter focusin", show).on("mouseleave focusout", scheduleHide);
    } else {
        $target.on("click", function(e) {
            e.preventDefault();
            if ($tip && $tip.hasClass("tooltip-open")) {
                hide();
            } else {
                show();
            }
        });
    }

    tooltip.all.push({ target: $target[0], tip: function() { return $tip && $tip[0]; }, hide: hide });
}

tooltip.all = [];

// Clicking anywhere but a tooltip or its element, or pressing Escape, closes it.
$(document).on("click", function(e) {
    tooltip.all.forEach(function(t) {
        var tip = t.tip();
        if (tip && !t.target.contains(e.target) && !tip.contains(e.target)) {
            t.hide();
        }
    });
}).on("keydown", function(e) {
    if (e.key === "Escape") {
        tooltip.all.forEach(function(t) { t.hide(); });
    }
});

// Hides every open tooltip except the given one.
tooltip.hideAll = function($except) {
    $(".tooltip.tooltip-open").not($except || []).removeClass("tooltip-open");
};


/* Tabs: a container with the class "tabs" whose first list is of links to sections within it
   (<a href="#bio">). Only the chosen section is shown. The section named in the URL is shown
   first, or else the first one. Choosing a section triggers a "tabchange" event on the
   container, with the tab's list item and the section: .on("tabchange", function(e, ui) {
   ui.newTab, ui.newPanel }). The container's activateTab(index) shows a section.

   The container gets the class "tabs-ready", its list "tabs-nav", each item "tabs-tab" (and the
   chosen one "tabs-tab-active"), each link "tabs-anchor", and each section "tabs-panel", which
   the site's CSS styles, and the ARIA attributes of tabs. Each link, not its list item, is the
   tab, and the one that's focused: a tab can't have a link inside it. */
function makeTabs(container) {
    var $container = $(container);
    var $nav = $container.find("ul, ol").first();
    var $items = $nav.children("li").filter(function() {
        var href = $(this).children("a").attr("href") || "";
        return href.charAt(0) === "#" && href.length > 1;
    });
    if (!$items.length) {
        return;
    }
    makeTabs.count = makeTabs.count || 0;

    var $panels = $();
    $items.each(function() {
        var $a = $(this).children("a");
        var id = $a.attr("id") || "tab-" + (++makeTabs.count);
        var panel = document.getElementById($a.attr("href").slice(1));
        $a.attr({ id: id, role: "tab", "aria-controls": $a.attr("href").slice(1) }).addClass("tabs-anchor");
        $(this).attr("role", "presentation").addClass("tabs-tab");
        $(panel).attr({ role: "tabpanel", "aria-labelledby": id })
            .addClass("tabs-panel");
        $panels = $panels.add(panel);
    });

    $container.addClass("tabs-ready");
    $nav.attr("role", "tablist").addClass("tabs-nav");

    function activate(index, focus) {
        $items.each(function(i) {
            var active = i === index;
            $(this).toggleClass("tabs-tab-active", active);
            $(this).children("a").attr({ tabindex: active ? "0" : "-1", "aria-selected": active });
        });
        $panels.each(function(i) {
            $(this).attr("aria-hidden", i !== index).css("display", i === index ? "" : "none");
        });
        if (focus) {
            $items.eq(index).children("a").trigger("focus");
        }
        $container.trigger("tabchange", [{ newTab: $items.eq(index), newPanel: $panels.eq(index) }]);
    }

    $items.on("click", function(e) {
        e.preventDefault();
        activate($items.index(this));
    }).on("keydown", function(e) {
        var index = $items.index(this);
        var next = { ArrowRight: index + 1, ArrowDown: index + 1, ArrowLeft: index - 1, ArrowUp: index - 1, Home: 0, End: $items.length - 1 }[e.key];
        if (e.key === "Enter" || e.key === " ") {
            e.preventDefault();
            activate(index);
        } else if (next !== undefined) {
            e.preventDefault();
            activate((next + $items.length) % $items.length, true);
        }
    });

    var hash = window.location.hash;
    var initial = hash ? $items.index($items.filter(function() {
        return $(this).children("a").attr("href") === hash;
    })) : -1;
    container.activateTab = function(index) { activate(index); };
    activate(initial >= 0 ? initial : 0);
}


/* The slide-out tab: an element fixed at the right edge of the window, off it but for its
   handle, which slides it out when clicked, and back when clicked again, or when anything else
   on the page is, or when Escape is pressed. */
function slideOutTab(panel, handle) {
    var $panel = $(panel);
    var $handle = $(handle);

    function setOpen(open) {
        $panel.toggleClass("slide-out-open", open);
        $handle.attr("aria-expanded", open);
    }

    $panel.addClass("slide-out");
    $handle.addClass("slide-out-handle").attr({ role: "button", "aria-expanded": "false" });
    // Only after it's in place, so that it doesn't visibly slide there as the page loads.
    setTimeout(function() { $panel.addClass("slide-out-ready"); }, 0);

    $handle.on("click", function(e) {
        e.preventDefault();
        setOpen(!$panel.hasClass("slide-out-open"));
    });
    $(document).on("click", function(e) {
        if (!$panel.is(e.target) && !$panel.has(e.target).length) {
            setOpen(false);
        }
    }).on("keydown", function(e) {
        if (e.key === "Escape") {
            setOpen(false);
        }
    });
}


/* Maps. Mapbox GL JS is about 2 MB, so a page loads it only when a map is about to come into view
   (a map on a hidden tab, when the tab is shown). whenMapNear(element, callback) loads Mapbox's
   script and style sheet, turns off its telemetry, and then calls back, which sets the access
   token and makes the map. With { turf: true }, it loads Turf, too. */
var loadedAssets = {};

function loadAsset(url) {
    if (!loadedAssets[url]) {
        loadedAssets[url] = new Promise(function(resolve, reject) {
            var element;
            if (/\.css$/.test(url)) {
                element = document.createElement("link");
                element.rel = "stylesheet";
                element.href = url;
            } else {
                element = document.createElement("script");
                element.src = url;
            }
            element.onload = resolve;
            element.onerror = reject;
            document.head.appendChild(element);
        });
    }
    return loadedAssets[url];
}

function whenMapNear(element, options, callback) {
    if (typeof options === "function") {
        callback = options;
        options = {};
    }
    if (typeof element === "string") {
        element = document.getElementById(element);
    }
    if (!element) {
        return;
    }

    function load() {
        var assets = [
            loadAsset("/js/vendor/mapbox-gl/dist/mapbox-gl.css"),
            loadAsset("/js/vendor/mapbox-gl/dist/mapbox-gl.js")
        ];
        if (options.turf) {
            assets.push(loadAsset("/js/vendor/@turf/turf/turf.min.js"));
        }
        Promise.all(assets).then(function() {
            if (mapboxgl.config && typeof mapboxgl.config === "object") {
                mapboxgl.config.EVENTS_URL = null;
            }
            if (typeof mapboxgl.setTelemetryEnabled === "function") {
                mapboxgl.setTelemetryEnabled(false);
            }
            callback();
        }, function() {
            element.textContent = "The map couldn’t be loaded.";
        });
    }

    if (!("IntersectionObserver" in window)) {
        load();
        return;
    }
    var observer = new IntersectionObserver(function(entries) {
        if (entries.some(function(entry) { return entry.isIntersecting; })) {
            observer.disconnect();
            load();
        }
    }, { rootMargin: "400px" });
    observer.observe(element);
}
