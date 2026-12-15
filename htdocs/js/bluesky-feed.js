/*
 * Bluesky feed
 *
 * Shows a legislator's three most recent Bluesky posts (not replies, and not reposts of others'
 * posts), newest first, in a .bluesky-feed element that has the handle in data-handle, as
 * legislator.php makes it. The visitor's browser gets them from Bluesky's public API, which needs
 * no login and allows requests from other sites, only when the element is first shown (it's a
 * tab), so that nobody who doesn't open the tab sends Bluesky a request.
 */
(function () {
    'use strict';

    var API = 'https://public.api.bsky.app/xrpc/app.bsky.feed.getAuthorFeed';
    var COUNT = 3;

    // Reposts are in the feed too, so ask for enough to find three of their own posts among them.
    var FETCH = 30;

    Array.prototype.forEach.call(document.querySelectorAll('.bluesky-feed'), function (root) {
        var loaded = false;

        function loadIfShown() {
            // The tabs (makeTabs(), in functions.js) mark the panel that's showing aria-hidden="false".
            if (!loaded && root.getAttribute('aria-hidden') === 'false') {
                loaded = true;
                load(root);
            }
        }

        // The tabs announce each change with a jQuery event, "tabchange", including the first,
        // which may already have happened (if the page was opened at #social).
        $(document).on('tabchange', loadIfShown);
        $(loadIfShown);
    });

    function load(root) {
        var handle = root.getAttribute('data-handle');
        var list = root.querySelector('.bluesky-posts');
        var status = root.querySelector('.bluesky-status');
        var profile = 'https://bsky.app/profile/' + encodeURIComponent(handle);

        status.textContent = 'Loading…';

        fetch(API + '?actor=' + encodeURIComponent(handle) + '&filter=posts_no_replies&limit=' + FETCH)
            .then(function (response) {
                if (!response.ok) {
                    throw new Error('Bluesky returned ' + response.status);
                }
                return response.json();
            })
            .then(function (data) {
                var posts = (data.feed || [])
                    .filter(function (item) { return !item.reason; })
                    .map(function (item) { return item.post; })
                    .sort(function (a, b) { return postDate(b) - postDate(a); })
                    .slice(0, COUNT);

                if (posts.length === 0) {
                    status.textContent = '';
                    status.appendChild(link(profile, 'No recent posts. See their profile on Bluesky.'));
                    return;
                }

                posts.forEach(function (post) {
                    list.appendChild(renderPost(post));
                });
                status.textContent = '';
                status.appendChild(link(profile, 'More on Bluesky'));
            })
            .catch(function () {
                status.textContent = 'Bluesky’s posts couldn’t be loaded. ';
                status.appendChild(link(profile, 'See them on Bluesky.'));
            });
    }

    function postDate(post) {
        return new Date(post.record.createdAt || post.indexedAt).getTime() || 0;
    }

    // The post's address on bsky.app: its URI is at://{did}/app.bsky.feed.post/{rkey}.
    function postUrl(post) {
        return 'https://bsky.app/profile/' + encodeURIComponent(post.author.handle)
            + '/post/' + encodeURIComponent(post.uri.split('/').pop());
    }

    /*
     * A post, laid out roughly as Bluesky lays it out: the author's picture beside a header of
     * their name, handle, and the date (which links to the post), then what they wrote, anything
     * embedded in it, and how many replies, reposts, and likes it has.
     */
    function renderPost(post) {
        var li = el('li', 'bluesky-post');
        li.appendChild(avatar(post.author, 'bluesky-post-avatar'));

        var body = el('div', 'bluesky-post-body');

        var header = authorHeader(post.author, 'bluesky-post-header');
        var meta = el('span', 'bluesky-post-meta');
        meta.appendChild(document.createTextNode(' · '));
        var time = el('time');
        var date = new Date(postDate(post));
        time.setAttribute('datetime', date.toISOString());
        time.textContent = date.toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' });
        var a = link(postUrl(post), '');
        a.appendChild(time);
        meta.appendChild(a);
        header.appendChild(meta);
        body.appendChild(header);

        if (post.record.text) {
            var text = el('p', 'bluesky-post-text');
            appendRichText(text, post.record.text, post.record.facets || []);
            body.appendChild(text);
        }

        if (post.embed) {
            appendEmbed(body, post.embed, post);
        }

        body.appendChild(stats(post));
        li.appendChild(body);

        return li;
    }

    // The author's name (or, if they've given none, their handle), then their handle.
    function authorHeader(author, className) {
        var header = el('p', className);
        var name = el('span', 'bluesky-post-name');
        name.textContent = author.displayName || author.handle;
        header.appendChild(name);
        if (author.displayName && author.displayName !== author.handle) {
            var handle = el('span', 'bluesky-post-handle');
            handle.textContent = ' @' + author.handle;
            header.appendChild(handle);
        }
        return header;
    }

    // The author's picture, or a circle with their initial if they have none. Their name is beside
    // it, so it's decorative.
    function avatar(author, className) {
        var url = safeUrl(author.avatar);
        if (url) {
            var image = img(url, '');
            image.className = className;
            return image;
        }
        var blank = el('span', className + ' bluesky-post-avatar-blank');
        blank.setAttribute('aria-hidden', 'true');
        blank.textContent = (author.displayName || author.handle || '?').charAt(0).toUpperCase();
        return blank;
    }

    // Outlines of Bluesky's reply, repost, and like buttons, as SVG paths in a 24-unit square.
    var ICONS = {
        reply: 'M4 4.5h16a1.5 1.5 0 0 1 1.5 1.5v10a1.5 1.5 0 0 1-1.5 1.5h-8.5l-5 4v-4H4A1.5 1.5 0 0 1 2.5 16V6A1.5 1.5 0 0 1 4 4.5z',
        repost: 'M17 2.5l3.5 3.5-3.5 3.5M3.5 11.5V9a3 3 0 0 1 3-3h14M7 21.5L3.5 18 7 14.5M20.5 12.5V15a3 3 0 0 1-3 3h-14',
        like: 'M12 20.5s-7.5-4.5-9.3-9C1.4 8.3 3.5 4.5 7 4.5c2.1 0 3.5 1.2 5 3 1.5-1.8 2.9-3 5-3 3.5 0 5.6 3.8 4.3 7-1.8 4.5-9.3 9-9.3 9z'
    };

    // How many replies, reposts, and likes the post has, each with its icon. A screen reader reads
    // each as, e.g., "3 replies".
    function stats(post) {
        var list = el('p', 'bluesky-post-stats');
        [
            ['reply', post.replyCount, 'reply', 'replies'],
            ['repost', post.repostCount, 'repost', 'reposts'],
            ['like', post.likeCount, 'like', 'likes']
        ].forEach(function (stat) {
            var count = Number(stat[1]) || 0;
            var item = el('span', 'bluesky-post-stat');
            item.appendChild(icon(ICONS[stat[0]]));
            item.appendChild(document.createTextNode(count.toLocaleString('en-US')));
            var label = el('span', 'bluesky-post-stat-label');
            label.textContent = ' ' + (count === 1 ? stat[2] : stat[3]);
            item.appendChild(label);
            list.appendChild(item);
        });
        return list;
    }

    function icon(path) {
        var ns = 'http://www.w3.org/2000/svg';
        var svg = document.createElementNS(ns, 'svg');
        svg.setAttribute('viewBox', '0 0 24 24');
        svg.setAttribute('aria-hidden', 'true');
        svg.setAttribute('focusable', 'false');
        var shape = document.createElementNS(ns, 'path');
        shape.setAttribute('d', path);
        svg.appendChild(shape);
        return svg;
    }

    /*
     * A post's text, with its links, mentions, and hashtags made into links. These "facets" give
     * their spans of the text in bytes of its UTF-8, not in characters.
     */
    function appendRichText(parent, text, facets) {
        var bytes = new TextEncoder().encode(text);
        var decoder = new TextDecoder();
        var at = 0;

        facets
            .filter(function (f) { return f.index && f.features && f.features.length; })
            .sort(function (a, b) { return a.index.byteStart - b.index.byteStart; })
            .forEach(function (facet) {
                var start = facet.index.byteStart;
                var end = facet.index.byteEnd;
                var href = facetUrl(facet.features[0]);
                if (start < at || end > bytes.length || end <= start || !href) {
                    return;
                }
                parent.appendChild(document.createTextNode(decoder.decode(bytes.slice(at, start))));
                parent.appendChild(link(href, decoder.decode(bytes.slice(start, end))));
                at = end;
            });

        parent.appendChild(document.createTextNode(decoder.decode(bytes.slice(at))));
    }

    function facetUrl(feature) {
        switch (feature.$type) {
            case 'app.bsky.richtext.facet#link':
                return safeUrl(feature.uri);
            case 'app.bsky.richtext.facet#mention':
                return 'https://bsky.app/profile/' + encodeURIComponent(feature.did);
            case 'app.bsky.richtext.facet#tag':
                return 'https://bsky.app/hashtag/' + encodeURIComponent(feature.tag);
        }
        return null;
    }

    // Only web addresses: a post could link to anything, javascript: included.
    function safeUrl(url) {
        return /^https?:\/\//i.test(url || '') ? url : null;
    }

    // Images, a video's thumbnail, a link's card, or a quoted post (or a quote and media both).
    function appendEmbed(parent, embed, post) {
        switch (embed.$type) {
            case 'app.bsky.embed.images#view':
                var images = el('div', 'bluesky-post-images');
                var count = embed.images.length;
                embed.images.forEach(function (image, i) {
                    var a = link(safeUrl(image.fullsize) || postUrl(post), '');
                    // Many posters don't describe their images, but each link needs a name.
                    a.appendChild(img(image.thumb, image.alt
                        || (count > 1 ? 'Image ' + (i + 1) + ' of ' + count : 'Image')));
                    images.appendChild(a);
                });
                parent.appendChild(images);
                break;

            case 'app.bsky.embed.video#view':
                if (embed.thumbnail) {
                    var video = el('div', 'bluesky-post-images');
                    var a = link(postUrl(post), '');
                    a.appendChild(img(embed.thumbnail, embed.alt || 'Video'));
                    video.appendChild(a);
                    parent.appendChild(video);
                }
                break;

            case 'app.bsky.embed.external#view':
                var href = safeUrl(embed.external.uri);
                if (href) {
                    // The whole card is clickable (see the CSS), through its title's link.
                    var card = el('div', 'bluesky-post-card');
                    var thumb = safeUrl(embed.external.thumb);
                    if (thumb) {
                        var picture = img(thumb, '');
                        picture.className = 'bluesky-post-card-thumb';
                        card.appendChild(picture);
                    }
                    var about = el('div', 'bluesky-post-card-text');
                    var title = el('p', 'bluesky-post-card-title');
                    title.appendChild(link(href, embed.external.title || href));
                    about.appendChild(title);
                    if (embed.external.description) {
                        var description = el('p', 'bluesky-post-card-description');
                        description.textContent = embed.external.description;
                        about.appendChild(description);
                    }
                    var host = el('p', 'bluesky-post-host');
                    host.textContent = new URL(href).hostname.replace(/^www\./, '');
                    about.appendChild(host);
                    card.appendChild(about);
                    parent.appendChild(card);
                }
                break;

            case 'app.bsky.embed.record#view':
                var quoted = embed.record;
                if (quoted && quoted.$type === 'app.bsky.embed.record#viewRecord' && quoted.value) {
                    var quote = el('blockquote', 'bluesky-post-quote');
                    var who = authorHeader(quoted.author, 'bluesky-post-quote-author');
                    who.insertBefore(avatar(quoted.author, 'bluesky-post-quote-avatar'), who.firstChild);
                    // The name links to the quoted post.
                    var name = who.querySelector('.bluesky-post-name');
                    var quoteLink = link(postUrl(quoted), name.textContent);
                    quoteLink.className = 'bluesky-post-name';
                    who.replaceChild(quoteLink, name);
                    quote.appendChild(who);
                    var text = el('p', 'bluesky-post-text');
                    appendRichText(text, quoted.value.text || '', quoted.value.facets || []);
                    quote.appendChild(text);
                    parent.appendChild(quote);
                }
                break;

            case 'app.bsky.embed.recordWithMedia#view':
                appendEmbed(parent, embed.media, post);
                appendEmbed(parent, embed.record, post);
                break;
        }
    }

    function el(name, className) {
        var node = document.createElement(name);
        if (className) {
            node.className = className;
        }
        return node;
    }

    function link(href, text) {
        var a = el('a');
        a.href = href;
        a.textContent = text;
        return a;
    }

    function img(src, alt) {
        var image = el('img');
        image.src = src;
        image.alt = alt || '';
        image.loading = 'lazy';
        return image;
    }
})();
