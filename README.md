# moodle-course-sync

Publish a Git repository of Markdown files as a Moodle course. The repository is the single source of truth: every
push to `master` updates the course, and nobody edits the course in Moodle by hand.

This repository contains three pieces, versioned together:

| Piece | Path | What it does |
|---|---|---|
| Moodle plugin `local_coursesync` | `moodle/local/coursesync` | Web services that create or update pages, subsections and links by a stable *idnumber*, idempotently. |
| Publisher `coursesync` | `src/coursesync` | Reads the content repository and calls the web services (`sync`); also writes Markdown for pandoc (`build`). |
| Reusable workflow | `.github/workflows/publish.yml` | Check → dry run → sync → combined DOCX/HTML document, for any content repository. |

Used by [welcome-pack](https://github.com/ASBTEC/welcome-pack) and
[informatica-docs](https://github.com/ASBTEC/informatica-docs).

## Content repository layout

```
course.yml                  course configuration (see below)
content/<section>/*.md      one file per activity, ordered by `order`
img/                        images, referenced with relative paths
.github/workflows/publish.yml   calls the reusable workflow
```

### `course.yml`

```yaml
name: Welcome pack ASBTEC        # course name (document title)
moodle_url: https://formacio.asbtec.cat
courseid: 4                      # or the MOODLE_COURSE_ID variable
idprefix: wp-                    # every managed activity's idnumber starts with it
orphans: hide                    # activities no longer in the repo: hide | keep
lang: ca
edit_url: https://github.com/ASBTEC/welcome-pack/edit/master/   # "edit this page" footer (optional)
repo_url: https://github.com/ASBTEC/welcome-pack                # notice in generated documents (optional)
youtube_as_links: true           # stop Moodle's media filter from embedding YouTube links (default true)
texts:                           # optional; defaults are in Catalan
  doc_title: Documentació        # name of the page inside a subsection
  edit_footer: Aquest contingut es genera automàticament des de <a href="{url}">GitHub</a>. No l'editis a Moodle.
  document_title: "{course}"
  document_notice: Document generat automàticament des de {repo}. No l'editis.
  resources_heading: Recursos

sections:
  - key: benvinguda              # folder content/<key>, unless `dir` is given
    position: 0                  # position among the sections listed on the course page (0 = general)
    name: Benvinguda a ASBTEC
    summary_file: content/benvinguda.md   # or `summary: text`
  - key: tasques
    position: 1
    name: Tasques obligatòries
    dir: content/tasques         # optional
```

Sections are addressed by **position**, not by Moodle section number: subsections also take section numbers, and
those change when a section is added. (`number` is accepted as an alias of `position`.)

### Front matter of each file

```yaml
---
id: wp-perfil            # stable idnumber in Moodle. Never change it once published (completion is tied to it).
title: Configura el teu perfil
order: 10                # order inside the section
completion: manual       # none | manual | view
draft: true              # optional: not published
resources:               # optional: links of this activity
  - name: Formulari de sol·licitud
    url: https://forms.gle/...
    id: formulari        # optional; defaults to the name as a slug. Changing it creates a new activity.
doc_title: Documentació  # optional: overrides texts.doc_title
---
```

- **Without** `resources`, the file becomes one Page activity (idnumber `id`).
- **With** `resources`, it becomes a Subsection named `title` (idnumber `id--sub`) holding the page (idnumber `id`,
  named `doc_title`, with the completion rule) and one URL activity per resource (idnumber `id--<resource>`, no
  completion). In generated documents, the resources are a list at the top of the activity.

Refer to resources by name in the text instead of repeating the links.

## Publishing from a content repository

`.github/workflows/publish.yml` of the content repository:

```yaml
name: Publish
on:
  push:
    branches: [master]
  pull_request:
  workflow_dispatch:
jobs:
  publish:
    uses: ASBTEC/moodle-course-sync/.github/workflows/publish.yml@v1
    with:
      document-name: welcome-pack
      moodle-course-id: ${{ vars.MOODLE_COURSE_ID }}
    secrets: inherit
```

In the content repository, create the environment `moodle` with the secret `MOODLE_TOKEN`, and the variable
`MOODLE_COURSE_ID`.

Locally:

```bash
pip install "git+https://github.com/ASBTEC/moodle-course-sync@v1"
coursesync check
MOODLE_COURSE_ID=4 coursesync sync --dry-run
MOODLE_TOKEN=... coursesync sync
coursesync build --out build/course.md                      # whole course
coursesync build --section tasques --out build/tasques.md   # one section (e.g. one PDF per section)
```

## Moodle setup (once per site, plus a token per course)

1. **Moodle 4.5 or later** with the *Subsection* activity (`mod_subsection`) enabled.
2. **Plugin.** Zip `moodle/local/coursesync` (the zip must contain the `coursesync/` folder) and install it from
   *Site administration → Plugins → Install plugins*, or copy it to `public/local/coursesync` and run
   `php admin/cli/upgrade.php`.
3. **Web services.** Enable web services and the REST protocol.
4. **Service user per content repository.** Create a user (authentication *Web services authentication*, not *No login*, which Moodle
   rejects for web services; leave *Force password change* off), give it the *Teacher* (editing)
   role **only in that repository's course**, and a system role with `webservice/rest:use`. One user per repository
   means a leaked token only exposes one course.
5. **Token.** In the predefined service *Course sync from repositories* (`coursesync`), authorise the user and create
   a token (optionally limited by IP). Store it as `MOODLE_TOKEN` in the repository's `moodle` environment.
6. **Course.** Create the course, turn on completion tracking, and set its id as `MOODLE_COURSE_ID`.

## Enrolling everyone from an email domain (optional)

`moodle/local/domaincohort` is a separate, independent plugin (`local_domaincohort`). When a user logs in with an
address of a configured domain, it adds them to a cohort. Moodle's *Cohort sync* enrolment then enrols them in every
course that uses that cohort, so new SSO accounts get the course on their first login.

1. Install the plugin from a ZIP of `moodle/local/domaincohort`.
2. Create a system cohort, then set the domains and the cohort in *Site administration → Plugins → Local plugins →
   Cohort by email domain*.
3. In the course, add the *Cohort sync* enrolment method with that cohort and the *Student* role.

Existing users join at their next login. Users are never removed from the cohort automatically.

## Web services

| Function | What it does |
|---|---|
| `local_coursesync_info` | Plugin version; the publisher refuses to run against an older plugin. |
| `local_coursesync_ensure_section` | Creates the listed section at a position if needed, sets its name and summary, returns its current number. |
| `local_coursesync_upsert_page` | Creates or updates a Page by idnumber, with its images. Writes nothing when nothing changed. |
| `local_coursesync_upsert_subsection` | Creates or updates a Subsection by idnumber; returns its section number. |
| `local_coursesync_upsert_url` | Creates or updates a URL activity (opens directly) by idnumber. |
| `local_coursesync_order_section` | Puts the given activities at the end of a section, in order. |
| `local_coursesync_list_managed` | Lists activities whose idnumber starts with a prefix (to hide orphans). |

The `coursesync` service also includes `core_course_edit_module` (hide orphans) and `core_webservice_get_site_info`.

## Releasing

Bump `version.php` (plugin) and/or `src/coursesync/__init__.py` + `pyproject.toml` (publisher). If the publisher needs
a newer plugin, raise `MIN_PLUGIN_VERSION`. Tag `vX.Y.Z` and move the major tag: `git tag -f v1 && git push -f origin v1`.
