# icms_mcp — Drupal module

mcp_server tools that expose ICMS-specific operations to MCP clients (in our
case, the iqual `drupal-bridge` ADK agent on Cloud Run).

## What it ships

Tools (`src/Plugin/mcp_server/Tool/`), advertised under their tool id:

| Tool (wire name)                  | Purpose                                                                                  |
| --------------------------------- | ---------------------------------------------------------------------------------------- |
| `get_icms_catalog`       | Compact normalized v2 manifest with hash, indexes, capabilities, descriptions, fields, options and existing taxonomy vocabularies. |
| `get_icms_component_contract` | Full contracts for selected node, paragraph or media bundles, optionally including paragraph children. |
| `get_frontend_theme_files` | Read-only: the Nuxt frontend's theme layer as it is on this target (`app.config.ts`, `theme/*.css`, `base/typography.css`, `utilities/utilities.css`, `project/*.css`, `tailwind.css`, `nuxt.config.ts`, `package.json`), from `<repo>/frontend` (`ICMS_MCP_FRONTEND_DIR` overrides), so a design handoff can be diffed against what the project already themes. |
| `validate_pivot`         | Drupal-side validation of an `icms-drupal-import-handoff-v1` pivot.                       |
| `import_pivot`           | Transactional create/update of node + paragraphs + translations. Honours `strategy` and HITL gate. |
| `import_taxonomy_terms`  | Upsert one vocabulary's terms (uuid/name identity, hierarchy, translations). Step 3, before nodes. |
| `import_menu_links`      | Upsert one menu's links, parents before children; node links resolve via the source-key field, and a parent whose page is missing is kept disabled so its children keep their place. A link the target already has under the same parent (same page, or same title) is taken over instead of doubled: its target is corrected when wrong, nothing else is changed (`action: matched` / `relinked`). Step 3, after nodes. |
| `lookup_existing_node`   | The node an import of a source page would land on: by canonical source URL (the source-key field), and with `path_alias` / `is_front_page` also a page built by hand at the same path (`matched_by: alias \| front_page \| adopted`). |
| `get_icms_layout_examples` | Read-only: the site's reference examples of each layout bundle and option combination, from the showcase page declared in `icms_mcp.catalog_examples` and its menu children. `{indexHash, pages, examples: [{id, paragraphId, bundle, options, storedOptions, pagePath, ordinal, siblingCount, title, children, references?}], skipped}`. `references` (`{field: [nid]}`) names the public pages a layout lists by reference, for a preview that needs pages to show before the real ones exist. |
| `rewrite_node_links`     | Post-import pass: `{from, to}` replacements applied to `href`s in text fields and link-field uris (exact, or by resolved `#fragment`) on the node, its translations and its paragraphs. Anchors → `#<paragraph id>`, document links → the stored file's URL. A link-field uri is stored only in a form `Url::fromUri()` accepts (see *Link fields*). |
| `set_front_page`         | Make an imported, published node the site front page (`system.site page.front`). |
| `delete_preview_pages`   | Delete the preview pages of one scope (see *Preview pages*). |
| `update_node_references` | Final reference pass: path-addressed write of `entity_reference` / `link` fields on the node or a (nested) paragraph (`{langcode?, path: [{field?, index}], expect_bundle?, field, value}`), translation-aware, saved only on change, one transaction, idempotent. Lets a page imported before the pages it references get its teasers and buttons without a re-import (which would recreate paragraph ids). |
| `read_node`              | Read back a node per language: `{status, title, path_alias, fields, paragraphs: [{id, sequence, bundle, translated, status, fields, children}]}`, references with their labels, booleans as `true`/`false`. For checking what landed against what was sent (job title, publication type, per-language paragraph status). |

`import_pivot` also reports what it created: `paragraphs [{sequence, id, revision_id, children: {field: count}}]`
(top-level layout paragraphs) and `media [{sourceUrl, mediaId, bundle, fileUrl, fileUrlAbsolute}]`
(every media resolved, translations included), which the migrator's post-import link pass
consumes. `fileUrl` is root-relative (`/sites/default/files/…`) so rewritten links keep
working when the site changes host. A media descriptor's `caption` is written into the
media's `field_caption` when the media type has one and the media has no caption yet. Its `terms` (`[{uuid?, name}]`, the source media's categories) tag every empty taxonomy reference field of the media type with the terms that exist in that field's vocabularies, matched by uuid, then by name; a term is never created there. Remote files are stored under the source's own path when it is under a
Drupal files directory (`public://2023-07/Report.pdf`), else under
`public://icms_mcp/<sha256>.<ext>` (a media route's extension comes from the
response), and reused by source URL on re-runs. `pivot.target.linkedDocuments
[{src, title}]` — files only linked from text — are created as unplaced document
media. A translation's paragraph `status` is applied per language.

**Link fields.** Every writer (`import_pivot` for node fields, the default language,
translations and nested paragraphs, `rewrite_node_links`, `update_node_references`,
`import_menu_links`) stores a link uri only in a form `Url::fromUri()` accepts. A bare
path, query or fragment (`/sites/default/files/x.pdf`, `?page=2`, `#4711`) gets
`internal:`; `<front>`, `<nolink>`, `<none>` and `<button>` become what the core link
widget stores (`internal:/`, `route:<nolink>`, …). A value that cannot be made valid
(`www.example.com`, `internal:entity:node/5`, `internal:https://…`, `entity:node/`,
`tel:117`) is left out and named in `warnings` (`import_pivot`, `rewrite_node_links`),
`rejected` (`update_node_references`) or as an `unresolved` link (`import_menu_links`). `rewrite_node_links` also heals bare uris an earlier run
left behind on the entities it walks (`normalized`).

The catalog also carries `editorTextStyles`: per text format, the CKEditor 5 style
plugin's styles (label, tag, classes) and the classes the format allows on text tags —
what a source's `lead` / `small` / blockquote text can bind to, and what a design
handoff's type scale still has to add.

### Translations: symmetric by default, detached on demand

A translation in `import_pivot`'s `translations[]` is written one of three ways,
chosen by the spec, never by the field's translatability alone:

| Spec | Written as | Summary `paragraphs_mode` |
| --- | --- | --- |
| `structureMatch: true` | into translations of the **shared** paragraph entities, by position, after a structure re-check | `symmetric` |
| `structureMatch: true` on a node flagged `icms_detached_content` | its **own** tree, built from the same specs as `mode: "detached"` (see below) | `detached`, with a `note` |
| `mode: "detached"` | its **own** single-language paragraph tree on the translation's field rows (ICMS detached content, ICMS-768 — unreleased) | `detached` |
| neither | scalar node fields only, with the `reason` | `shared` (`cloned` on a flagged node, see below) |

Detached needs two things on the target, both reported by the catalog: the bundle's
layouts field translatable (`nodeTypes.<bundle>.paragraphsFieldTranslatable`) and the
`icms_detached_content` node base field (`detachedContent.supported`). The
default-language import sets the flag like any other node attribute
(`node.attributes.icms_detached_content: true`); without it the ICMS presave hook
would mirror the original's paragraphs back over the translation on the next
editorial save, so `writeTranslations` refuses a detached translation on an
unflagged node and says why in `reason`. A new translation of a detached node is
saved once empty before its paragraphs are set, so the ICMS hook has nothing to
clone and the imported list is the one that stays. On a target that ships detached content the
field is translatable for every page: an attached page still takes the
symmetric path, which is why `structureMatch` decides and not the field.

On a flagged node every translation renders its own list, so a structure-matched
language there is written as its own tree too, never into the original's shared
paragraphs (where its text would not show). Fields the project fills from the page
(`fieldsFromPage`) come from that language's page. A re-import replaces each
language's own tree and deletes the translation's previous root paragraphs (with
all their revisions), as the default-language import does with its own; paragraphs
the default language references are never deleted. A tree the target cannot hold
(an unknown field or bundle, nesting deeper than 8) costs that language's sections
only: its paragraphs roll back, the page and the other languages are still
imported, and the summary entry gives the `reason`.

A translation of a flagged node that has no sections of its own (`structureMatch:
false`, no paragraphs, an unstamped spec, or a tree that failed as above) is never
saved empty: it gets the default language's sections, which ICMS clones into its
language (`paragraphs_mode: cloned`, untranslated text, with a `note`). If a
translation of a flagged node still ends up without sections while the default
language's list is not empty, its summary entry has `status: error` and an `error`
text, and the text is also added to the import's `warnings`.

The post-import passes follow the same trees: on a flagged node `rewrite_node_links`
also rewrites each translation's own sections, and an `update_node_references`
update with a `langcode` walks its `path` through that translation's own list.

A list field's definition carries its stored values (`allowedValues`), as the project
configured them: a client writes one of these or the save fails (a listing type a
project added, such as `latest`, is only known from here).

The catalog manifest lists the published items of the paragraphs library
(`libraryItems`: id, uuid, label, the component each holds and that component's
title per language). A migration links a source section to the item holding the
same block (a `from_library` component whose reference names the item by
`{uuid}` or `{target_id}`) instead of creating the block on every page. The
import never creates a library item; a reference to an item that is gone is
left empty with a warning.

`get_icms_catalog` intentionally replaces the old expanded v1 response. Use
`get_icms_component_contract` for details; clients should cache by
`catalogHash`. Component guidance and option definitions ship under `resources/`,
can be overridden through `icms_mcp.catalog_descriptions` and
`icms_mcp.catalog_options`, and expose alter hooks documented in
`icms_mcp.api.php`. A description entry carries `summary` (the component's
`description`), the prose lists `useWhen` / `avoidWhen` / `similarTo`
(`guidance`), `minItems`, and optionally `sourcePatterns`: the source system's
component names this bundle is the home for (`[slider, animatedslider]` on a
project's hero slider). The content migrator applies `sourcePatterns` as a
declared mapping before its own rules, so list only components verified against
real pages; everything inferred stays in the prose lists. `sourceRegions: [side]`
on a bundle a node's paragraph slot targets (a sidebar bundle) declares that
content the source placed in a narrow side column belongs in that slot rather
than in the page content; without it the migrator never moves content between
slots. `sideBox: { text: <field> }` on a layout that shows body copy with a
box beside it (a contact person with a portrait) names the text field of that
box; the migrator can then import a row of main text beside a narrow column of
side content as that one layout (main text = body, the column's words in the
named field, its picture in the layout's media field). Without it side content
is always a component of its own. `sourceRowClasses: [<class>, …]` on a layout
is for a source row that is a component only by convention (a band of short
facts written as a plain text row with a class on it): the migrator types a row
carrying all the listed classes after this layout and maps it here.
`standsInFor: [<bundle>, …]` on a layout that only some node types allow (a
product page's own hero) names the layouts it replaces there: a section type is
mapped once for the whole site, and on a node type that does not allow the
mapped layout but allows this one, the section is imported as this one instead
of a generic fallback. `pageFields: [body]` on a NODE type's entry
(`descriptions.node.<bundle>`) declares the node fields this project's page
template shows on the page itself, outside the paragraphs (a lead above the
content). The catalog passes it on as `nodeTypes.<bundle>.pageFields`; the
migrator then leaves that content in the field instead of repeating it as a
paragraph. Without it a page is assumed to show its paragraphs only.

### Section fields that come from the page

A component that lists what belongs to its page (the products of the page's
own industry) needs the page's term on the section. A source site has no
such value to migrate. The project declares the pairing on the bundle:

```yaml
# icms_mcp.catalog_descriptions
descriptions:
  paragraph:
    example_layout_related:
      fieldsFromPage:
        field_example_topic: field_page_topic   # section field: page field
```

When a page is imported, each top-level section of that bundle gets the
page's value in that field, if the field is empty, the page has a value and
both fields hold the same kind of value. A value the import sent is kept.

### Options: what each value does

On a site with a blökkli schema file (`paragraphs_blokkli.settings: schema_file`)
every paragraph bundle lists its own options under `optionDefinitions`:
`{type, default, values, label, valueLabels, displayAs, group}`. `valueLabels`
are the words an editor sees in blökkli for each value. A relative
`schema_file` is resolved against the working directory and then the Drupal
root; a site whose schema cannot be read falls back to the packaged option list
on every `icms_layout_*` bundle instead of advertising bundles without options.

A key or a label does not say what a value does to the layout. That is
declared: `resources/blokkli-options.yml` for what holds on every ICMS site,
the project's `icms_mcp.catalog_options` for its own components.

```yaml
# icms_mcp.catalog_options
options:
  teaserVariant:
    description: "How each teaser is laid out."
    effects:
      teaser: "Image above, then title and text."
      spotlight: "Image fills the card, title on top of it."
    bundles:
      example_layout_teasers:        # only where this bundle differs
        effects:
          spotlight: "Large image left, text right."
```

`description` and `effects` are merged into each bundle's
`optionDefinitions[<option>]`, the bundle entry over the option-wide one, and
only for values that bundle offers.

### Source backgrounds: decoration the target draws itself

A source row can paint a picture behind its text. The content migrator reads
that as text on a picture (a hero), which is wrong when the picture is only
decoration. The project lists such files by name:

```yaml
# icms_mcp.catalog_options
sourceBackgrounds:
  - { file: 'Circles Blue.png', option: bgCircles, value: true }
  - { file: 'World map.png' }
```

A row behind which one of these files sits stays an ordinary section. With
`option` / `value` it gets that option (shown as the preset at the migrator's
option step); without them the picture is left out. Any other background
picture is treated as before. The list is passed on as the catalog's
`sourceBackgrounds`, file names lower-cased.

### Enforced values: what every migrated component gets

Some presentation choices belong to the project, not to the migration: every
title styled as an H1, pictures never cropped, sliders always dark. Declare
them once:

```yaml
# icms_mcp.catalog_options
enforced:
  - { bundle: icms_layout_text_media, option: imageFormat, value: auto }
  - { bundle: icms_layout_text_media, option: width, value: narrow }
  - { bundle: project_layout_hero_slider, option: colorMode, value: dark }
  - { bundle: '*', field: field_icms_title_style, value: heading-1 }
```

Each entry names a paragraph `bundle` (`'*'` = every bundle that has it),
either a blökkli `option` or a paragraph `field`, and the `value`. The content
migrator writes these last, over its proposal, a reviewer's choice and a
replayed recipe, and shows them as locked in the cockpit. The list is passed
on as the catalog's `enforced`.

An entry can be limited: `node_type` to pages of one content type, `when` to
components whose source section has a picture (`picture`) or none
(`no-picture`), and `text_longer_than` to components where a paragraph of an
item's text is longer than that many characters — for a theme that cuts item
text after a few lines:

```yaml
  - { bundle: icms_layout_cards, option: cardVariant, value: fact, text_longer_than: 130 }
```

`source_block` limits an entry to components whose source section places one of
the named blocks: `block:<block id>`, `view:<view id>` or
`view:<view id>:<display id>`, one name or a list. Use it where one component
stands for several source listings and a field says which one:

```yaml
  - { bundle: project_layout_listing, field: field_project_list, value: 'Related news', source_block: ['view:news:related'] }
  - { bundle: project_layout_listing, field: field_project_list, value: 'All news', source_block: ['view:news:overview'] }
```

A name of another form drops the entry.

### Text classes: how the source's text styles are written

A source text style (a lead paragraph, small print) arrives as a class the
target's text format does not know. Say what it becomes:

```yaml
# icms_mcp.catalog_options
textClasses:
  - { from: p.lead, to: 'p.text-lead > span.text-primary' }
```

`from` is one element with one class; `to` the markup written instead, outer
to inner: the element takes the first step's tag and classes, each further
step wraps its content. The classes must be ones the text format allows. The
list is passed on as the catalog's `textClasses`; without it the class is
passed on unchanged.

### Media: what each bundle's file field accepts

Every media bundle with a file source lists `fileExtensions` in the catalog.
An SVG goes to the `icon` bundle where a field allows it; otherwise to the
`image` bundle, but only on a site whose image bundle accepts `svg`. Without
either, the import reports that no allowed bundle can hold the file.

### Examples: where each combination can be seen

A project that builds a showcase (one page per component, one section per
option combination) declares its root page:

```yaml
# icms_mcp.catalog_examples
root: '/showcase'      # path alias, node id or node uuid
menu: ''               # menu the pages are linked in; empty = any
max_depth: 3           # menu levels below the root
langcode: ''           # empty = the root page's language
```

`get_icms_layout_examples` then lists every published top-level layout
paragraph on the root and its menu children: its bundle, the options it renders
with (schema defaults, then what is stored, typed), the page's public path and
its `paragraphId` (the ICMS frontend renders a layout as
`<section id="<paragraph id>">`) and its 1-based `ordinal` among the page's
published layouts, so the section can be found on the public page. Only pages an anonymous visitor can open are listed;
the rest is reported under `skipped`. `indexHash` changes when an example
moves, appears, disappears or changes options. The catalog reports
`examples.configured`.


#### Building the showcase

A project that has none yet, or has new layouts since, builds one with:

```bash
drush icms-mcp:showcase                 # build or refresh
drush icms-mcp:showcase --bundles=icms_layout_teasers,icms_layout_cards
drush icms-mcp:showcase-delete          # remove everything it wrote
```

It writes one page per layout bundle the page type allows, below the declared
root (a root page at `/showcase` is created, and declared, when none is), each
linked in the menu under the root, in one of two sub-menus: first the site's own
layouts, named after the site, then "ICMS" with the layouts whose machine name
starts with `icms_` or `blokkli_`. The sub-menus have no page of their own and
take one of the `max_depth` levels. A page holds one section with the defaults
and one per other option value, each changing a single option; an option that
only shows while a checkbox of its group is on (slider columns) gets that
checkbox with it. The values that change the layout come first, then every
colour, then every spacing. An element with options of its own (the style of a
button) shows each value once. A layout that holds several items (cards,
slides) has one more section with a single item. The section's first text field names the value
it shows. Sections are filled with
sample text and three sample images drawn on the spot, so it builds on an
environment that reaches no other host. A field that takes documents or icons
gets three small PDFs or SVG icons, made the same way. A sample media of a
type with a caption field gets a caption, so a layout that can show captions
has one to show; sample media of an earlier run get theirs on the next run.

An option, or a value of an option, that the project added to an ICMS layout is
not on the page of that layout. The layout then has a second page, linked in the
site's sub-menu, with a section for the defaults and one per value the project
added. What ICMS ships is listed in `resources/icms-options.yml`: update it when
ICMS gets a new option. Options of an element inside a layout are not split.

When the added option defaults to a look of the project, name the value that
shows the layout as ICMS ships it. The sections of the ICMS page get that value:

```yaml
# icms_mcp.catalog_options
options:
  quoteVariant:
    icmsValue: slider     # or below bundles.<bundle>, for one layout only
```

A module that adds a showcase page of its own after the command gives it a
source key `https://icms-showcase.invalid/page/<name>#<hash>` and links it with
`ShowcaseBuilder::linkPage()`, which picks the sub-menu by that name.

A root page the command created lists every published page below it in the
menu, hand-built ones too, each with a link and, for a generated page, the
component's description from the catalog. The list is rewritten when a page is
added, renamed or removed or a description changes; that replaces what was
edited on the root page. It is not part of the example index. A page added
after the command ran is listed on the next run. A root page built by hand is
left as it is.

What a listing shows is chosen in a field of the layout, not in an option: all,
the chosen topics, the topics of the page. Each other value of such a field
(a required list field with one value) gets a section too. The showcase pages
and two of the three sample nodes carry a sample topic, the third another, so
a listing filtered by topic shows two items where one that lists all shows
three.

A media field that takes more than photos gets a section per other media
type: a remote video (a public sample video, the one sample that needs another
host; left out where it is not reached), and a video file (a four-second MP4
the module ships in `resources/showcase/`, for a video type that takes MP4;
any other type shows media the site already has, when it has any).

A layout without a short text of its own (media, a slider) cannot say which
value a section shows. A text layout before each of its sections does. The
example index leaves these labels out and gives their text as the `title` of
the example after them; `ordinal` still counts them, as the public page does.

A layout that lists or references content shows nothing without content it
can list. Every content type therefore gets three published sample nodes, also
where the site has content of its own: an event that is over is not listed
(`--no-samples` skips this).

The sample nodes stay in the showcase. Every Search API query leaves them out
(the site's listings and its search), except a query for a showcase page,
which keeps only them. A listing query does not name its page; two of its
conditions do: a node listing leaves out the node it sits on (`nid <> …`), and
a listing by topic names the showcase's sample terms. An event listing over
occurrences, which leaves out no node, shows the samples only when it filters
by a sample topic. Tag a query `icms_mcp_showcase_unfiltered` to see
everything.

Everything is marked and safe to remove: pages and sample nodes carry a source
key under `https://icms-showcase.invalid/`, which no migrated page can have;
sample images and menu links have uuids derived from their name. A second run
updates what changed and leaves the rest alone, so paragraph ids and the
`indexHash` stay stable. Pages built by hand under the same root are never
touched, and stay in the index next to the generated ones.

What a variant looks like still has to be written by a person, from the
rendered pages, into `icms_mcp.catalog_options`.


## Preview pages

A reviewer deciding which layout a kind of source section becomes wants to see
that section in the layout, not a showcase example. A client does that with
the tools it already has:

1. `import_pivot` a page that holds the one section, with the source URL
   `https://icms-preview.invalid/<scope>/<name>` and a path alias out of the
   way (`/migration-preview/<scope>/<name>`), published so a browser can load
   it.
2. Load the page and look at it.
3. `delete_preview_pages` with the same `scope`.

`<scope>` is a token of letters, digits, `_` and `-`, six or more long,
typically a run id. `delete_preview_pages` deletes the nodes whose source key
starts with that scope's prefix and nothing else: `.invalid` is a reserved
host, so no page imported from a real source and no page built by hand can
carry such a key. Media a preview imported stays; a later import of the real
page reuses it.

While they exist, preview pages are published content: listings, the sitemap
and the search index may show them. Delete them as soon as they have been
looked at, and use previews on a preview environment, not on production.

## Behaviour summary

- **Validation runs on every import.** `import_pivot` calls `validate_pivot`
  first and refuses to write a contract with any issues.
- **Open edges get bottom spacing.** A layout paragraph with `spacingBottom: none`
  gets the option's default (or `small`, when the bundle accepts it) when it is the
  last paragraph of the page, or when it has a `colorScheme` the next paragraph does
  not share (its coloured band ends there). A band continued by the same colour and
  any other value are left alone. The change is reported as
  `paragraphs[].spacingAdjusted`.
- **HITL gate.** If `metadata.review_decision == "review_required"`, the
  import returns `status: pending_review` unless the caller passes
  `approve: true`. `review_decision == "blocked"` always refuses.
- **Strategies** (`metadata.strategy`):
  - `skip` → if a node with the same `idempotence_key` exists, return
    `status: skipped` without writing.
  - `update` / `skip-or-update` → load and rewrite the existing node, replacing
    its paragraph children (old paragraphs are deleted after the node save
    commits, so a failure leaves the previous content intact). Cleanup uses
    paragraph entity IDs rather than historical revision IDs, allowing an
    update to repair a node that contains a stale paragraph revision reference.
  - `fail-if-exists` → returns `status: conflict` if a node with the same
    `idempotence_key` already exists.
- **Pages that exist before the migration.** A node the migration did not
  write but that sits at the page's path (or is the front page, for the source
  front page) is matched after the source key and the identity field:
  `matched_by: alias | front_page`. Only a node without a source key and of
  the same bundle qualifies. It is never written or duplicated silently:
  - no `metadata.on_unmanaged` → `status: conflict`,
    `code: existing_unmanaged_node`, with `existing {nid, bundle, title, url}`;
  - `on_unmanaged: keep` → the node only receives the source key
    (`action: adopted`, `kept: true`), so menu links, references and text links
    to the source page resolve to it. It stays `matched_by: adopted` on later
    runs, which again need a decision;
  - `on_unmanaged: overwrite` → the normal update path, whatever the run's
    strategy; from then on it is an imported page.
  A hand-built page of another bundle at that path returns `status: conflict`,
  `code: existing_unmanaged_node_other_bundle`.
- **Transactional.** All writes run inside a `database->startTransaction()`.
  Any throw inside the write path triggers a `rollBack()` and surfaces as
  `status: error`.
- **Audit journal.** Every outcome (`created` / `updated` / `skipped` /
  `conflict` / `error`) is logged to the `icms_mcp` logger channel with
  `idempotence_key`, `batch_id`, `run_id` in the context so you can correlate
  in `/admin/reports/dblog`.
- **Private pivot log.** Every payload received by `validate_pivot` or
  `import_pivot` is saved as formatted JSON under
  `private://icms_mcp/pivots`. The resulting URI is returned as
  `pivot_log_uri`. Disable this diagnostic log with
  `drush state:set icms_mcp.log_pivots 0`.

## Prerequisites on the target site

Two field machine names are configurable via `state` (defaults shown):

| State key                     | Default                  | Purpose                                                                   |
| ----------------------------- | ------------------------ | ------------------------------------------------------------------------- |
| `icms_mcp.source_key_field`   | `field_icms_source_key`  | Plain string field (max 512) on every migrated node bundle storing the agent's `idempotence_key`. |
| `icms_mcp.layouts_field`      | `field_icms_paragraphs`  | `entity_reference_revisions` field on `icms_page` that holds layout paragraphs. |
| `icms_mcp.identity_fields`    | `{}`                     | Per bundle, the field that identifies a node that exists **before** the migration — e.g. `{"icms_product": "field_icms_product_id"}` for products an ERP feed created. A page whose attributes carry that field updates the matching node instead of creating a twin, and stamps its source key on it. Several matches, or a node another page already claimed, are refused with a warning and the page creates a new node. Reported in the catalog as `site.identityFields`. |

The **source-key field is owned by this module** — it is pure migration
infrastructure, so install/update hooks create it on every node bundle,
new bundles get it automatically, and `import_pivot` recreates it when a
config import dropped it. After the module (or an update) first creates it
on an environment, export config (`drush cex`) so the next config import
keeps it. The **layouts field** stays your site's responsibility: it is part
of the ICMS content model. If the defaults don't match your install:

```bash
ddev drush state:set icms_mcp.source_key_field field_my_source_key
ddev drush state:set icms_mcp.layouts_field field_my_paragraphs
ddev drush state:set icms_mcp.identity_fields '{"icms_product": "field_icms_product_id"}'
```

`validate_pivot` and `get_icms_catalog` both surface a clear error when
either field is missing, so misconfiguration is caught before the first
import attempt.

## Install

The full stack (drupal/mcp_server, simple_oauth, consumers) is pulled in
transitively — nothing else to require on the target project.

mcp_server **2.0.0-beta4 or newer** is required: beta4 moved tool discovery
from `src/Plugin/Tool/` to `src/Plugin/mcp_server/Tool/`, where this module's
tools now live. On an older beta the site answers `/mcp` normally and
advertises no tools at all, which the migration agent reports as "Drupal MCP
tool not advertised by target site".

```bash
ddev composer require 'iqual/icms_mcp'
ddev drush en icms_mcp -y     # prints the OAuth client credentials ONCE
ddev drush cex -y             # consumer, scope, and role are config
```

## Authentication — OAuth 2.1 client_credentials

Everything is provisioned on install (and on `drush updb`, update 10104):

1. **Signing keys** generated under `private://simple_oauth/` and wired into
   `simple_oauth.settings` as a stream URI — the private file system is never
   served and never in git, and the exported setting is valid in every
   environment (DDEV, Upsun mount, production). Skipped when the site already
   has keys. Install is refused when no `file_private_path` is configured.
2. An **`icms_mcp` OAuth scope** with ROLE granularity: access tokens carry
   exactly the `icms_mcp` role's permissions (`access mcp server`,
   `use icms_mcp tools`), nothing more.
3. A **confidential consumer** (`client_id: icms_mcp`, client_credentials
   grant, 1h tokens) bound to a **passwordless** `icms_mcp` service user —
   nothing can log in as it; only tokens act through it.
4. The `client_id` + `client_secret` are printed **exactly once** — paste
   them into the cockpit connection form. Rotate any time:
   `ddev drush icms-mcp:rotate-secret`. Uninstall deletes consumer, scope,
   user, and role — no standing credential outside the migration window.

Token flow (what the agent does for you):

```bash
curl -X POST https://<site>/oauth/token \
  -d 'grant_type=client_credentials&client_id=icms_mcp&client_secret=<secret>&scope=icms_mcp'
# → {access_token, expires_in: 3600}
curl -X POST https://<site>/mcp -H 'Authorization: Bearer <access_token>' ...
```

**Router note (ICMS/Varnish):** the path whitelist that passes requests to
Drupal must include `/mcp` AND `/oauth` — otherwise token requests land in
the Nuxt frontend as 404s.

The module ships a route subscriber that allows the `oauth2` authentication
provider on `/mcp` (mcp_server's route declares `_auth: ['cookie']`, and an
explicit `_auth` list excludes even global providers).

## Why MCP tools and not a custom REST/JSON:API endpoint?

Reuse + provenance. Every MCP-enabled client (Claude Desktop / Cursor / the
ADK `McpToolset`) discovers the tools automatically, the OAuth + RBAC layer
comes from `drupal/mcp_server` and `simple_oauth`, and we get the
streamable-HTTP transport, schema validation, and permission gating for free.

## Moving keys that were generated inside the project

Earlier versions generated the pair at `<project>/keys/`, inside the
repository. If a site still has them there (`ddev drush cget simple_oauth.settings`),
regenerate into the private file system — anything signed with the old pair
stops validating, which is the point if they were ever committed:

```bash
ddev drush simple-oauth:generate-keys private://simple_oauth
ddev drush cset simple_oauth.settings public_key private://simple_oauth/public.key -y
ddev drush cset simple_oauth.settings private_key private://simple_oauth/private.key -y
ddev drush cex -y
rm -rf drupal/keys   # and purge them from git history if they were pushed
```
