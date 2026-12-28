/* Suggestions as you type, for each search box that has data-suggest: bills, legislators,
   committees, and subjects, each of which goes to its page, and searches (from /search/suggest/; see
   class.SearchSuggestions.php). Click one, or choose it with the arrow keys and Enter. Escape
   closes the list. With nothing chosen, Enter searches for what was typed, as ever. */
(function() {
    "use strict";

    var known = {};

    function attach(input, n) {
        var form = input.form;
        var list = document.createElement("ul");
        var timer = null;
        var request = null;
        var active = -1;
        var shown = [];

        list.id = "search-suggestions-" + n;
        list.className = "search-suggestions";
        list.setAttribute("role", "listbox");
        list.setAttribute("aria-label", "Suggestions");
        list.hidden = true;
        // The list is placed within the form, beneath the box.
        form.classList.add("has-search-suggestions");
        form.appendChild(list);
        input.setAttribute("autocomplete", "off");
        input.setAttribute("role", "combobox");
        input.setAttribute("aria-autocomplete", "list");
        input.setAttribute("aria-expanded", "false");
        input.setAttribute("aria-controls", list.id);

        function close() {
            clearTimeout(timer);
            if (request) {
                request.abort();
                request = null;
            }
            list.hidden = true;
            list.textContent = "";
            input.setAttribute("aria-expanded", "false");
            input.removeAttribute("aria-activedescendant");
            active = -1;
            shown = [];
        }

        function highlight(index) {
            active = index;
            Array.prototype.forEach.call(list.children, function(option, i) {
                option.classList.toggle("active", i === index);
                option.setAttribute("aria-selected", i === index ? "true" : "false");
            });
            input.setAttribute("aria-activedescendant", list.children[index].id);
            list.children[index].scrollIntoView({ block: "nearest" });
        }

        function choose(suggestion) {
            close();
            if (suggestion.url) {
                window.location.href = suggestion.url;
            } else {
                input.value = suggestion.label;
                form.submit();
            }
        }

        function show(suggestions) {
            if (!suggestions.length) {
                close();
                return;
            }
            list.textContent = "";
            active = -1;
            shown = suggestions;
            input.removeAttribute("aria-activedescendant");
            suggestions.forEach(function(suggestion, i) {
                var option = document.createElement("li");
                var kind = document.createElement("span");
                option.id = list.id + "-" + i;
                option.setAttribute("role", "option");
                option.setAttribute("aria-selected", "false");
                option.textContent = suggestion.label + " ";
                kind.className = "kind";
                kind.textContent = suggestion.kind;
                option.appendChild(kind);
                // Before the box loses focus, which would close the list.
                option.addEventListener("mousedown", function(e) {
                    e.preventDefault();
                });
                option.addEventListener("click", function() {
                    choose(suggestion);
                });
                list.appendChild(option);
            });
            list.style.left = input.offsetLeft + "px";
            list.style.top = (input.offsetTop + input.offsetHeight) + "px";
            list.style.width = input.offsetWidth + "px";
            list.hidden = false;
            input.setAttribute("aria-expanded", "true");
        }

        function suggest() {
            var typed = input.value.trim().toLowerCase();
            if (request) {
                request.abort();
                request = null;
            }
            if (typed.length < 2) {
                close();
                return;
            }
            if (Object.prototype.hasOwnProperty.call(known, typed)) {
                show(known[typed]);
                return;
            }
            request = new AbortController();
            fetch("/search/suggest/?q=" + encodeURIComponent(typed), { signal: request.signal })
                .then(function(response) {
                    return response.ok ? response.json() : [];
                })
                .then(function(suggestions) {
                    known[typed] = suggestions;
                    // Unless more has been typed since, or the box has been left.
                    if (input.value.trim().toLowerCase() === typed && document.activeElement === input) {
                        show(suggestions);
                    }
                })
                .catch(function() {
                    // Interrupted by more typing, or failed: the search box works without this.
                });
        }

        input.addEventListener("input", function() {
            clearTimeout(timer);
            timer = setTimeout(suggest, 200);
        });
        input.addEventListener("keydown", function(e) {
            if (e.isComposing || list.hidden) {
                return;
            }
            if (e.key === "ArrowDown") {
                e.preventDefault();
                highlight((active + 1) % shown.length);
            } else if (e.key === "ArrowUp") {
                e.preventDefault();
                highlight(active <= 0 ? shown.length - 1 : active - 1);
            } else if (e.key === "Enter" && active >= 0) {
                e.preventDefault();
                choose(shown[active]);
            } else if (e.key === "Escape") {
                e.preventDefault();
                close();
            }
        });
        input.addEventListener("blur", close);
        form.addEventListener("submit", close);
    }

    document.addEventListener("DOMContentLoaded", function() {
        document.querySelectorAll("input[data-suggest]").forEach(attach);
    });
})();
