/////
// POPITUP
// Pop up a new window.
/////
function openpopup(popurl) {
	window.open(popurl,"","width=300,height=300,scrollbars,resizable");
}

// Set the date in the menu bar
$( document ).ready(function(){
    date = $.datepicker.formatDate('DD, MM dd, yy', new Date());
    $("#date").text(date);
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
    }

    span.innerHTML = ARROW;
}

function getParent(el, pTagName) {
	if (el == null) return null;
	else if (el.nodeType == 1 && el.tagName.toLowerCase() == pTagName.toLowerCase())	// Gecko bug, supposed to be uppercase
		return el;
	else
		return getParent(el.parentNode, pTagName);
}
function ts_sort_date(a,b) {
    // y2k notes: two digit years less than 50 are treated as 20XX, greater than 50 are treated as 19XX
    aa = ts_getInnerText(a.cells[SORT_COLUMN_INDEX]);
    bb = ts_getInnerText(b.cells[SORT_COLUMN_INDEX]);
    if (aa.length == 10) {
        dt1 = aa.substr(6,4)+aa.substr(3,2)+aa.substr(0,2);
    } else {
        yr = aa.substr(6,2);
        if (parseInt(yr) < 50) { yr = '20'+yr; } else { yr = '19'+yr; }
        dt1 = yr+aa.substr(3,2)+aa.substr(0,2);
    }
    if (bb.length == 10) {
        dt2 = bb.substr(6,4)+bb.substr(3,2)+bb.substr(0,2);
    } else {
        yr = bb.substr(6,2);
        if (parseInt(yr) < 50) { yr = '20'+yr; } else { yr = '19'+yr; }
        dt2 = yr+bb.substr(3,2)+bb.substr(0,2);
    }
    if (dt1==dt2) return 0;
    if (dt1<dt2) return -1;
    return 1;
}

function ts_sort_currency(a,b) {
    aa = ts_getInnerText(a.cells[SORT_COLUMN_INDEX]).replace(/[^0-9.]/g,'');
    bb = ts_getInnerText(b.cells[SORT_COLUMN_INDEX]).replace(/[^0-9.]/g,'');
    return parseFloat(aa) - parseFloat(bb);
}

function ts_sort_numeric(a,b) {
    aa = parseFloat(ts_getInnerText(a.cells[SORT_COLUMN_INDEX]));
    if (isNaN(aa)) aa = 0;
    bb = parseFloat(ts_getInnerText(b.cells[SORT_COLUMN_INDEX]));
    if (isNaN(bb)) bb = 0;
    return aa-bb;
}

function ts_sort_caseinsensitive(a,b) {
    aa = ts_getInnerText(a.cells[SORT_COLUMN_INDEX]).toLowerCase();
    bb = ts_getInnerText(b.cells[SORT_COLUMN_INDEX]).toLowerCase();
    if (aa==bb) return 0;
    if (aa<bb) return -1;
    return 1;
}

function ts_sort_default(a,b) {
    aa = ts_getInnerText(a.cells[SORT_COLUMN_INDEX]);
    bb = ts_getInnerText(b.cells[SORT_COLUMN_INDEX]);
    if (aa==bb) return 0;
    if (aa<bb) return -1;
    return 1;
}


function addEvent(elm, evType, fn, useCapture)
// addEvent and removeEvent
// cross-browser event handling for IE5+,  NS6 and Mozilla
// By Scott Andrew
{
  if (elm.addEventListener){
    elm.addEventListener(evType, fn, useCapture);
    return true;
  } else if (elm.attachEvent){
    var r = elm.attachEvent("on"+evType, fn);
    return r;
  }
}
