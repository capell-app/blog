# Changelog

All notable changes to `capell-app/blog` will be documented in this file.

## Unreleased

- Merging tags now shows on the Blog at once: the kept tag's page lists the merged tag's articles and the merged tag's address redirects, with stored pages on or off. The caches clear only once the merge has saved.
- A tag created from the article form now belongs to the article's site, so the site's tag lists and suggestions include it, and a tag the site already has is reused.
- Editing an article inside a larger save now rebuilds the cached listings only once that save completes, so a visitor arriving mid-save cannot leave the old list cached.
- Recent Articles and Tags in the footer use the full width of their column instead of one word to a line.
- Adding or removing an article's tags, from the article form or the bulk tag actions, now shows on the tag pages at once, with stored pages on or off. A save that leaves the tags as they were does not clear the whole site's stored pages.
- Rebuilt the cached listings when an article is published or unpublished by editing its dates, so the index, archive, tag and author pages show the change on the next request.
- Renaming an author, or changing their bio, now refreshes every stored blog page that shows them: the index, archive and tag listings and the author page.
- Saving, deleting or restoring an article now forgets the short-lived memory of addresses that did not resolve, so an article published after a visitor was told it did not exist is served at once instead of for 30 seconds of 404 responses that the HTML cache would then store.
- Declared the Blog cacheable: the index, archive, tag, author and article pages and the article meta and after-title hooks render nothing that belongs to one visitor, so the shared HTML cache can store them. Pages requested with a query string the cache does not allow-list are still rendered fresh and not stored.
- Replaced the Articles page subheading, which listed package features, with a plain description of the page.
- Sanitized admin-authored no-results rich text at the final Blog render boundary and added a hostile-content regression test.
- Added permanent redirects from merged tag aliases to canonical tag URLs, including alias-aware cache invalidation.
- Prepared package metadata and documentation for ongoing Capell 0.0.x package work.
