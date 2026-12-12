# Using Blog

This guide is for the people who run the blog: editors who write and publish articles, and owners deciding how much of the blog to switch on. No technical knowledge needed. Every step uses the labels you see on screen.

## Using Blog (editor how-to)

### How to write and publish an article

1. Open **Articles** in the admin navigation.
2. Click **New article**.
3. Give it a **Title**. This is the headline readers see.
4. Write your article in the body. You can add text, images, and other blocks just as you build any page.
5. Set the featured image through the article's quick editor: in **Settings**, choose **Image**. This image is used when the article is shared or listed.
6. Add **Tags** to group it with related articles (for example "Product news").
7. Save the article, then click **Publish now** when it is ready.

Your article is now live on the blog page.

![Create or update an article with publishing windows, metadata, layout selection, media, and tags.](screenshots/create-edit-article-form.png)

### How to save a draft and come back later

1. Save your work as a draft. For an article that is already published, click **Move back to draft** in the publish panel.
2. A draft stays private. Visitors never see it.
3. Reopen it any time from **Articles** (drafts are marked in the list) and keep working.
4. Click **Publish now** when it is ready.

### How to schedule an article for later

1. Create the article and save it as a draft. The create form and the quick editor have a **Publish on** field, but it only takes a blank or past date, so it cannot schedule a future article.
2. Open the saved article and use its publishing controls: **Publish on** to choose a future date and time, or **Reschedule** to move a date that is already set.
3. Confirm the article's status now reads **Scheduled**. If it still reads **Draft**, the date was not applied; set it again.
4. It stays hidden until that moment, then goes live on its own. You do not need to come back and publish it.

### How to set a featured image and tags

1. In the article's quick editor, choose **Image** under **Settings** to set the featured image. This is the picture used in listings and when the article is shared on social media.
2. Add one or more **Tags**. Each tag gets its own page, so readers can browse everything tagged "Guides", for example.

### How to set the author

In the article editor, choose a person in the **Author** field. Their name, photo and bio appear as the byline, and the article is listed on their author page. Leave it empty and the article is credited to whoever created it. Articles that existed before the field was added keep their creator as author.

### How to find published, draft, and scheduled articles

1. Open **Articles** in the admin navigation.
2. The list shows each article's status: **Published**, **Draft**, or **Scheduled**.
3. Use the filters at the top of the list to show only one status, or to filter by site or language.

![Review the article queue, publish windows, language coverage, and article status before editing content.](screenshots/articles-admin-index.png)

### How to feature articles on other pages

1. Edit any page where you want to show articles.
2. Add the **Article** widget to show a single article, or the **Related** widget to show articles related to the current one.
3. Choose how many articles appear and save the page.

## Rolling out Blog (for owners)

### Turn on first

- Articles and the blog page. This is the core of the package: writing, drafting, and publishing. Start here and get your team comfortable creating articles before adding anything else.

### Add when needed

| Need                                               | Enable                                           |
| -------------------------------------------------- | ------------------------------------------------ |
| Group articles by topic for readers to browse      | **Tags** (and the tag pages that come with them) |
| A browsable history of older posts                 | **Archives** (monthly archive pages)             |
| Show articles on other pages (home page, sidebars) | The **Article** and **Related** widgets          |
| Let readers subscribe in their reader app          | The blog's RSS/Atom feeds (on automatically)     |

### Don't enable yet

- Hold off on widgets and archive pages until you have a handful of published articles. They look empty otherwise.

### Who does what

| Role            | First useful screen                                                                                   |
| --------------- | ----------------------------------------------------------------------------------------------------- |
| Writer / editor | **Articles**: write, draft, schedule, publish                                                         |
| Site owner      | **Articles** list: see what is published vs in progress, plus the **Article health** dashboard widget |

## Troubleshooting for editors

| What you see                                            | What it means                                                                                                | What to do                                                                                                                                                           |
| ------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------ | -------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| My article isn't on the site                            | It is still a **Draft**, or its **Publish on** is in the future                                              | Open it, click **Publish now**, and check **Publish on** is not later than now                                                                                       |
| A scheduled article didn't appear                       | The publish time is still ahead, the application clock is wrong, or the page cache still has the old content | Check **Publish on** and the timezone. If HTML caching is enabled, ask the site administrator to check the scheduler, queue worker, and pending cache invalidations. |
| My change isn't showing on the live page                | The public page is still serving a cached copy                                                               | Wait a moment, or ask whoever manages caching to clear it for that page                                                                                              |
| The **Article health** widget shows an unexpected total | It summarises article statuses, top tags, and language coverage across the blog                              | Review the article list or translation coverage to find the records behind the total                                                                                 |
| A tag or archive page is empty                          | No published articles use that tag or fall in that month yet                                                 | Publish articles with that tag, or hide the empty page                                                                                                               |
