# Changelog

## Unreleased

- The form of a widget no longer offers words, buttons or a picture that its page does not show. What was already filled in stays.
- The button that copies an article says **Copy**, as it does for a page. A copy is numbered in its name and its address: **Fresh fish (2)**, `fresh-fish-2`. It is a draft and goes on sharing the layout of the article.
- When you change the address of a live article, its old address now leads to it, in every language, and you see the same message as for a page. Before, the old address answered "Page not found". Drafts that were never live keep no old address.
- When the blog page gets a new address, its articles move with it and their old addresses lead to the new ones.
- An address that still forwards to another article cannot be taken by a new one.

All notable changes to `capell-app/blog` will be documented in this file.

## Unreleased

- The list of articles offers its languages and tags in the filters again, on the tab for all sites too.
- An article without a summary prints its text once. Its opening stood above the text a second time.
- The archives page lists every month of a blog, not the newest twelve. A static export writes the page of every month.
- A language or a second spelling of the name with a web address of its own has a feed there. Where a site starts at a path, its pages name the feed at the address that answers.
- A feed describes itself in the language of its articles.
- Four dashboard widgets that no dashboard showed are gone, with the right **Articles widget** in the list of roles. Blog no longer names Insights as an optional extra, because only these widgets used it. An application that put one of them on a dashboard of its own takes it out there before the update.
- The list of articles opens with its address column when a site has no domain yet. It shows the path without a link. Before, it ended in a server error.
- A tags page whose layout is a copy lists every tag. It stopped at five when the footer of the layout showed tags too.
- An article that is restored from the bin has its tags again.
- Several articles can be deleted for good together from the list of articles. One that cannot be deleted stays in the bin.
- The polls of an article take votes again once it is restored from the bin. The sitemap and the menus hear of it as they do of a restored page.
- Lists, clean-ups and links between tables find their rows through an index. Run the new migration.
- The list of articles has one low row of tiles, as the list of pages has. SEO issues are one tile there, and **Posting rhythm** shows once **Show charts above lists** is on in the admin settings.
- Two of the example articles have pictures that fit them: a laptop on a desk, and a meeting room. They showed vases.
- The recent articles in the footer are one link each for the keyboard and a screen reader, not two. A click on the picture still opens the article. Needs Layout Builder 1.0.68 or later.
- The author and tag pages keep the author or tag they were opened for.
- The migration that lets roles which publish only articles keep publishing does so also on a server that runs only the public role. Before, it left them out there and did not run again. If that has happened, the update does not mend it: give those roles the right to publish pages in **Roles**. Needs the Core release that builds permission names without Filament Shield.
- The short form of an article keeps the picture chosen from the library, and leaves the article's other settings as they are. Needs the Core release that reads library pictures.
- An article with a picture from the library is no longer listed as one that needs a picture, and its share preview shows that picture. Needs the Core release that reads library pictures.
- The big heading of an article, the archive and the tags page shows the formatting the page's title was given with **Edit as HTML**.
- Names are shown exactly as typed in headings, lists and pickers, also when they hold signs such as `<` or `&`.
- The months of the archive and the tag behind an address are used again from the cache where `serializable_classes` is `false` in `config/cache.php`, as in a new Laravel application. They were worked out and stored again on each visit. Articles and tag lists follow with the Core release that stores records as plain rows. There is nothing to do after the update.
- An article has the same buttons as a page: **Save**, **Publish** or **Send for review**, and an arrow beside it with the rest, such as **Save as draft**, **Schedule**, **Unpublish** and **Duplicate as new draft**. The Publish box has no buttons of its own any more. Somebody who may not publish can now prepare changes to a live article: they wait in its draft. Needs the Core release with the new Save buttons.
- The menu of an article offers **New article**. It said "New page", though it made an article.
- The window that adds a widget says that **Popular Articles** and **Latest Articles** list articles. It said "Lists the newest pages".
- The latest articles stay out of the footer while there are none. Visitors saw the heading with "Check back later..." below it. The block is there again with the first article.
- The latest articles in the footer have their heading and dates in the language of the page, and so does the date above an article. A German page said "Recent Articles" and "20 Dec 2026".
- The settings of a related articles widget are saved again from its own form, and saving keeps the part that shows it.
- Adding Blog, and running its setup, installing it again or upgrading, leaves the layouts a site has already as they are. Before, the first setup put its latest articles, tags and archives beside every page. You find them in the Add widget window. A site that has them keeps them.
- Setup runs inside the admin when you add the extension there, also on a host that allows no commands.
- The upgrade that lets article roles keep publishing no longer stops on a site that treats records read one at a time as errors.
- `capell:blog-demo` writes three short articles that a small workspace would write, with fitting tags and pictures, in place of filler text. It writes each once: an article you change, rename or delete is left alone. `capell:blog-faker` still makes filler for developers.
- On an author's page, the author's name stands on a line of its own.
- Running `capell:blog-setup` again, installing the package again or adding a site keeps the layouts, sections, pages and page type settings you changed. The commands name the layouts and sections they left alone. Those nobody changed are still renewed. Layouts and sections from before this release have no record of what was installed, so they count as changed.
- A blog page you put on another layout, moved or gave another address is found again, so setup neither makes it twice nor moves it back.
- When you add a site in the admin, a notification names the layouts and sections that Blog left alone.
- `capell:blog-demo` and `capell:hero-demo` keep the hero settings, the hero slides and the words you changed or added, on every site, and say what they kept. A slide you removed stays away.
- `capell:blog-faker` gives example pictures only to the articles it makes. It used to give them to every article of the site.
- `capell:blog-setup` no longer stops with an error when there is more than one site.
- The months of the archive follow the site's access rules, and a list of tags counts published articles only.
- Restoring a version that was saved for an article's copy in a workspace, or one without words, no longer takes the article's tags off.
- A deleted article has a **Restore** button in its own row of the Articles list, as a deleted page has.
- Tag lists are refreshed once a changed tag is saved, so a visit during the save no longer keeps the old list.
- After updating, people whose role can edit pages but not publish them, such as Authors, can no longer publish, schedule or take down articles and send them for review instead; to let them publish again, open **Roles**, edit **Author** and tick **Publish** for pages. Every other role that could publish articles still can.
- An Author role that already holds **Publish** for pages keeps it, so those Authors go on publishing articles too. To take it away, open **Roles**, edit **Author** and clear **Publish** for pages.
- Where Capell is part of another application, the update changes none of that application's roles. Give **Publish** for pages to the roles that should publish articles.
- The picture of a live article follows the same review as the article: only somebody who may publish it can replace, change or delete it. Authors still change the pictures of their drafts.
- The article editor has **Preview** and **History** like a page. Each save keeps a version, and restoring one brings back the article's words, settings, address and tags. History starts with the first save after updating.
- An article's length is right after one save. It used to show, and could store, the length from the save before.
- A page that is not an article opens for its first visitor when it shows the Related articles widget.
- A page that shows the Article widget without being an article opens for visitors, also on a site that shows empty widgets.
- The blog list has calm cards that follow light and dark mode. An article without a picture no longer leaves an empty box, titles stop at three lines, and a short card is not stretched to match a tall one.
- Latest Articles and Popular Articles in a sidebar list six articles instead of five.
- The space above Latest Articles on an article page is one section, not two.
- An article that is hidden or set to noindex is no longer in the sitemap. Neither are the months of an Archive page set that way, or a month holding no other articles.
- On MySQL 8 the Archives page lists its months again. It was empty unless the article page type had once been given a **hidden** setting.
- Cannot be installed beside Publishing Studio 1.0.68 or older, which lacks a class this release uses. Update the two together; the admin would otherwise stop with an error.
- An Article widget can be created in the admin. The form had no name, key or type, so saving it failed with a database error.
- Publishing an article's draft in Publishing Studio replaces the live article and keeps its words and address. A duplicated article no longer shares its original's identity.
- Hiding the container that shows an article's text also keeps it out of `llms.txt`, Markdown copies, site search and the headless API. The feeds, the article list and the previous and next links no longer quote it either; an excerpt you typed stays.
- Merging tags now shows on the Blog at once: the kept tag's page lists the merged tag's articles and the merged tag's address redirects, with stored pages on or off. The caches clear only once the merge has saved.
- A tag created from the article form now belongs to the article's site, so the site's tag lists and suggestions include it, and a tag the site already has is reused.
- Editing an article inside a larger save now rebuilds the cached listings only once that save completes, so a visitor arriving mid-save cannot leave the old list cached.
- Recent Articles and Tags in the footer use the full width of their column instead of one word to a line.
- Adding or removing an article's tags, from the article form or the bulk tag actions, now shows on the tag pages at once, with stored pages on or off. A save that leaves the tags as they were does not clear the whole site's stored pages.
- Rebuilt the cached listings when an article is published or unpublished by editing its dates, so the index, archive, tag and author pages show the change on the next request.
- Renaming an author, or changing their bio, now refreshes every stored blog page that shows them: the index, archive and tag listings and the author page.
- An article that comes back from the bin gets its address back. When another page has that address by now, Capell says so and the article stays in the bin.
- Saving, deleting or restoring an article now forgets the short-lived memory of addresses that did not resolve, so an article published after a visitor was told it did not exist is served at once instead of for 30 seconds of 404 responses that the HTML cache would then store.
- Declared the Blog cacheable: the index, archive, tag, author and article pages and the article meta and after-title hooks render nothing that belongs to one visitor, so the shared HTML cache can store them. Pages requested with a query string the cache does not allow-list are still rendered fresh and not stored.
- Replaced the Articles page subheading, which listed package features, with a plain description of the page.
- Sanitized admin-authored no-results rich text at the final Blog render boundary and added a hostile-content regression test.
- Added permanent redirects from merged tag aliases to canonical tag URLs, including alias-aware cache invalidation.
- Prepared package metadata and documentation for ongoing Capell 0.0.x package work.
