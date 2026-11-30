/*
 * Shows a Richmond Sunlight portfolio on your website: its name, its bills, what's happened to
 * each, and your notes about them. Add this to your page where you want the portfolio to appear,
 * with your portfolio's ID (the five letters and numbers in its address on Richmond Sunlight:
 * https://www.richmondsunlight.com/portfolios/abc12/ is "abc12"). It must be a public portfolio.
 *
 *     <script src="https://www.richmondsunlight.com/js/portfolio-abc12.js"></script>
 *
 * It's plain HTML (a heading, paragraphs, and a list), with no styles of its own, so it looks like
 * the rest of your site. To style it, it's all in <section class="richmond-sunlight-portfolio">.
 * The portfolio is updated on your site within an hour of changing on Richmond Sunlight.
 *
 * Or save this file to your own site, and put your portfolio's ID here.
 */
var PORTFOLIO_ID = '';

(function () {
    'use strict';

    var API = 'https://api.richmondsunlight.com/1.1/photosynthesis/';
    var SITE = 'https://www.richmondsunlight.com/';

    // Where this script is on the page, which is where the portfolio goes. (This has to be found
    // now, while the script runs, not once the portfolio arrives.)
    var script = document.currentScript;
    if (!script) {
        return;
    }

    // The portfolio named above, in a copy of this file, or else in the script's address
    // (/js/portfolio-abc12.js). This file's own name, portfolio-embed.js, doesn't name one.
    var named = /\/portfolio-([a-z0-9]{5})\.js$/i.exec(new URL(script.src, document.baseURI).pathname);
    var id = (PORTFOLIO_ID || (named && named[1] !== 'embed' ? named[1] : '')).trim().toLowerCase();
    if (!/^[a-z0-9]{5}$/.test(id)) {
        return;
    }

    // An element, with its text (which is never read as HTML) and its attributes.
    function el(name, text, attributes) {
        var node = document.createElement(name);
        if (text) {
            node.textContent = text;
        }
        for (var key in attributes || {}) {
            node.setAttribute(key, attributes[key]);
        }
        return node;
    }

    function link(text, href) {
        return el('a', text, { href: href });
    }

    // "2025-02-04 00:00:00" as "February 4, 2025".
    function formatDate(date) {
        var parts = String(date).split(/[- ]/);
        return new Date(parts[0], parts[1] - 1, parts[2]).toLocaleDateString('en-US', {
            month: 'long', day: 'numeric', year: 'numeric'
        });
    }

    var section = el('section', '', { 'class': 'richmond-sunlight-portfolio' });
    script.parentNode.insertBefore(section, script.nextSibling);

    function show(portfolio) {
        var heading = el('h2');
        heading.appendChild(link(portfolio.name, portfolio.page));
        section.appendChild(heading);

        if (portfolio.notes) {
            section.appendChild(el('p', portfolio.notes));
        }
        if (portfolio.criteria && portfolio.criteria.description) {
            section.appendChild(el('p', portfolio.criteria.description + '.'));
        }

        if (portfolio.bills.length === 0) {
            section.appendChild(el('p', 'There are no bills in this portfolio yet.'));
        } else {
            var list = el('ul');
            portfolio.bills.forEach(function (bill) {
                var item = el('li');
                var number = el('strong');
                number.appendChild(link(bill.number.toUpperCase(), bill.url));
                item.appendChild(number);
                item.appendChild(document.createTextNode(': ' + bill.catch_line));
                if (bill.status) {
                    item.appendChild(el('br'));
                    item.appendChild(el('em', bill.status
                        + (bill.date ? ' (' + formatDate(bill.date) + ')' : '')));
                }
                if (bill.notes) {
                    item.appendChild(el('p', bill.notes));
                }
                list.appendChild(item);
            });
            section.appendChild(list);
        }
    }

    // If the portfolio can't be had, link to it instead.
    function fail() {
        var p = el('p');
        p.appendChild(link('See this portfolio on Richmond Sunlight', SITE + 'portfolios/' + id + '/'));
        p.appendChild(document.createTextNode('.'));
        section.appendChild(p);
    }

    fetch(API + id + '.json')
        .then(function (response) {
            if (!response.ok) {
                throw new Error('Portfolio ' + id + ': ' + response.status);
            }
            return response.json();
        })
        .then(show)
        .catch(fail);
}());
