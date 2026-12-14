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

    function renderPost(post) {
        var li = el('li', 'bluesky-post');

        if (post.record.text) {
            var text = el('p', 'bluesky-post-text');
            appendRichText(text, post.record.text, post.record.facets || []);
            li.appendChild(text);
        }

        if (post.embed) {
            appendEmbed(li, post.embed, post);
        }

        var meta = el('p', 'bluesky-post-meta');
        var time = el('time');
        var date = new Date(postDate(post));
        time.setAttribute('datetime', date.toISOString());
        time.textContent = date.toLocaleDateString('en-US', { month: 'long', day: 'numeric', year: 'numeric' });
        var a = link(postUrl(post), '');
        a.appendChild(time);
        meta.appendChild(a);
        li.appendChild(meta);

        return li;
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
                    var card = el('p', 'bluesky-post-card');
                    card.appendChild(link(href, embed.external.title || href));
                    var host = el('span', 'bluesky-post-host');
                    host.textContent = new URL(href).hostname.replace(/^www\./, '');
                    card.appendChild(host);
                    parent.appendChild(card);
                }
                break;

            case 'app.bsky.embed.record#view':
                var quoted = embed.record;
                if (quoted && quoted.$type === 'app.bsky.embed.record#viewRecord' && quoted.value) {
                    var quote = el('blockquote', 'bluesky-post-quote');
                    var who = el('p', 'bluesky-post-quote-author');
                    who.appendChild(link(postUrl(quoted), quoted.author.displayName || '@' + quoted.author.handle));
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
