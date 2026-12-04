# Rankmath AI SEO

WordPress plugin that bulk-writes your Rank Math SEO data with AI (Google Gemini, OpenAI or DeepSeek), one post at a time, from the admin screen. Every change is saved in a history log.

## Setup
![set meta key for ai detect & update](1.JPG)
![set settings for ai](2.JPG)
![set which rank math and featured image meta title description should update](3.JPG)

## What it can update

Rank Math meta title, meta description, focus keyword, post slug, and the featured image's title, alt text and description. You tick the fields you want; all of them are generated in a single request per post.

## Features

- Gemini, OpenAI and DeepSeek, each with its own API key, model and rate limits (Gemini free tier defaults: 15 requests/min, 500/day)
- Works with any public post type (posts, pages, WooCommerce products, ...)
- Token saving: only ticked fields are requested, only the start of each post is sent, output size is capped
- Optional instruction box (tone, call to action, store type, language)
- Skips posts already marked with the `is_rank_math_seo_updated` field; a built-in tab can create that checkbox meta box for post types that lack it
- Live progress, API-limit handling and a filterable history with old / new values

## Requirements

WordPress 5.6+, PHP 7.4+, [Rank Math SEO](https://wordpress.org/plugins/seo-by-rank-math/), and an API key for one provider.

## Install

1. Upload the `rankmath-ai-seo` folder to `wp-content/plugins/` (or upload the zip) and activate.
2. Open **Rankmath AI SEO** in the admin menu, go to **Settings**, add an API key and choose the fields and post types.
3. Optional: **Rank Math Meta Key Generate** tab, then **Generate** for post types that show "Not present".
4. **Run** tab: **Test API connection**, then **Start updating**. Keep the tab open while it runs.

## Notes

- API keys are stored in the `wp_options` table (`rmgs_settings`), not encrypted.
- Changing slugs alters live URLs (WordPress redirects the old one), so that option is off by default.
- Replacing the old `rankmath-gemini-seo` version: deactivate and delete it first. Settings and history stay in the database.
