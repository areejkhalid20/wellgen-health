# Setting up Sanity for the WellGen blog (free plan)

Sanity's Free plan is all you need. It allows 20 editors, 2 datasets and 10,000 documents, which is far more than the 133 articles. It never asks for a card, and if you reach a limit it stops; it does not bill you.

New projects start on a 30-day trial of the paid Growth plan. When the trial ends, the project moves back to Free on its own. You don't need to do anything, and there is nothing to cancel.

Run everything in PowerShell, starting in `C:\wellgen-site`.

## 1. Create the Sanity project and the editing app (Studio)

```powershell
cd C:\wellgen-site
npm create sanity@latest -- --project-name "WellGen Health" --dataset-default --template clean --typescript --output-path studio
```

- A browser tab opens asking you to log in. Use Google or GitHub, whichever you want the account to live under.
- If it asks about a plan, pick **Free**.
- If it asks "Would you like to add configuration files for a Sanity project in this Next.js folder?" or anything about Astro, answer **No**.
- If it asks which package manager to use, choose **npm**.

When it finishes you have a new `studio` folder. Open `studio\sanity.config.ts` and copy the `projectId` value (8 letters and numbers, for example `ab12cd34`).

## 2. Add the WellGen content types

Copy the four files from `C:\wellgen-site\sanity-setup\schemaTypes\` into `C:\wellgen-site\studio\schemaTypes\`, and choose **Replace** when Windows asks.

## 3. Tell the website where the blog lives

Create a file called `.env` in `C:\wellgen-site` (next to `package.json`), or add these lines if it already exists:

```
PUBLIC_SANITY_PROJECT_ID=ab12cd34
PUBLIC_SANITY_DATASET=production
SANITY_WRITE_TOKEN=
```

Replace `ab12cd34` with your project ID. `.env` is never pushed to GitHub.

## 4. Make a token for the one-time import

1. Go to https://www.sanity.io/manage and open **WellGen Health**.
2. Open **API**, then **Tokens**, then **Add API token**.
3. Name it `blog import` and set the permission to **Editor**.
4. Copy the token and paste it after `SANITY_WRITE_TOKEN=` in `.env`. Sanity only shows it once.

## 5. Copy the WordPress articles into Sanity

```powershell
npm install
npm run blog:import -- --limit 3
```

Open the Studio (step 6) and check those 3 articles. If they look right, import the rest:

```powershell
npm run blog:import
```

This takes a few minutes because every image is uploaded. You can run it again at any time:

- Posts that are already in Sanity are skipped, so edits you made in the Studio are safe.
- `--force` overwrites them with the WordPress version again.
- `--dry` converts the posts and prints the result without saving anything.

## 6. Open the Studio

```powershell
cd studio
npm run dev
```

The Studio opens at http://localhost:3333. You'll see **Post** and **Topic** there. The 8 topics have already been created by the import.

To let the team edit from anywhere without installing anything, publish the Studio to Sanity's free hosting:

```powershell
npx sanity deploy
```

It asks for a name; type `wellgen`. Editors then use https://wellgen.sanity.studio. Invite them under **Members** at sanity.io/manage. The Free plan allows 20 people.

## 7. See the blog on your site

```powershell
cd C:\wellgen-site
npm run dev
```

Then open http://localhost:4321/blog/.

## Writing a new article

1. In the Studio, open **Post**, then **Create**.
2. Fill in the title, click **Generate** next to Slug, set the date and choose a topic.
3. Write the article. Add questions under the **FAQs** tab and the SEO fields under the **SEO** tab.
4. Click **Publish**.

The live site picks up new articles the next time it rebuilds. Once hosting is set up, that happens once a day. An article with a future date stays hidden until that date.

## The `.env` token

`SANITY_WRITE_TOKEN` is only used by the import. Once the import is done you can delete the token at sanity.io/manage and remove the line from `.env`. The website itself only reads published articles and needs no token.
