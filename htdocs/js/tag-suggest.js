/* Suggestions of existing tags, for a text box of comma-separated tags. As the last tag is typed,
   a list of tags that begin with it appears beneath the box (from the API's tag-suggest, at the
   box's data-suggest-url). Clicking one, or choosing it with the arrow keys and Enter, puts it in
   place of what was typed. Escape closes the list. */
function tagSuggest(input) {
    var $input = $(input);
    var url = $input.data("suggest-url");
    var listId = input.id + "-suggestions";
    var $list = $('<ul class="tag-suggestions" role="listbox" hidden></ul>').attr("id", listId);
    var timer = null;
    var request = null;
    var active = -1;

    $input.after($list).attr({
        role: "combobox",
        "aria-autocomplete": "list",
        "aria-expanded": "false",
        "aria-controls": listId
    });

    // The tag being typed: whatever follows the last comma.
    function term() {
        var parts = $input.val().split(",");
        return $.trim(parts[parts.length - 1]);
    }

    function close() {
        $list.attr("hidden", true).empty();
        $input.attr("aria-expanded", "false").removeAttr("aria-activedescendant");
        active = -1;
    }

    function highlight(index) {
        var $options = $list.children();
        active = index;
        $options.removeClass("active").attr("aria-selected", "false");
        if (index >= 0) {
            var $option = $options.eq(index).addClass("active").attr("aria-selected", "true");
            $input.attr("aria-activedescendant", $option.attr("id"));
        } else {
            $input.removeAttr("aria-activedescendant");
        }
    }

    // Puts the tag in place of the one being typed, followed by a comma, ready for another.
    function choose(tag) {
        var parts = $input.val().split(",");
        parts[parts.length - 1] = (parts.length > 1 ? " " : "") + tag;
        $input.val(parts.join(",") + ", ").trigger("focus");
        close();
    }

    function show(tags) {
        $list.empty();
        tags.forEach(function(tag, i) {
            $('<li role="option" aria-selected="false"></li>')
                .attr("id", listId + "-" + i)
                .text(tag)
                .on("mousedown", function(e) {
                    // Before the box loses focus, which would close the list.
                    e.preventDefault();
                    choose(tag);
                })
                .appendTo($list);
        });
        if (tags.length) {
            $list.removeAttr("hidden");
            $input.attr("aria-expanded", "true");
            active = -1;
        } else {
            close();
        }
    }

    function suggest() {
        var typed = term();
        if (request) {
            request.abort();
        }
        if (typed.length < 2) {
            close();
            return;
        }
        request = $.getJSON(url, { term: typed }).done(function(tags) {
            // Unless more has been typed since.
            if (term() === typed) {
                show($.isArray(tags) ? tags : []);
            }
        });
    }

    $input.on("input", function() {
        clearTimeout(timer);
        timer = setTimeout(suggest, 200);
    }).on("keydown", function(e) {
        var count = $list.children().length;
        if ($list.attr("hidden") !== undefined || !count) {
            return;
        }
        if (e.key === "ArrowDown") {
            e.preventDefault();
            highlight((active + 1) % count);
        } else if (e.key === "ArrowUp") {
            e.preventDefault();
            highlight(active <= 0 ? count - 1 : active - 1);
        } else if (e.key === "Enter" && active >= 0) {
            e.preventDefault();
            choose($list.children().eq(active).text());
        } else if (e.key === "Escape") {
            e.preventDefault();
            close();
        }
    }).on("blur", close);
}
