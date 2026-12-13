"""coursesync: publish a repository of Markdown files as a Moodle course.

Single source of truth: the Markdown files of the content repository. This tool publishes them to:

  * Moodle (``sync``): one Page activity per file, through the local_coursesync web services. A file with
    ``resources`` in its front matter becomes a Subsection holding the page plus one URL activity per resource.
  * Markdown documents (``build``): one combined document, or one per section, for pandoc (DOCX/PDF/HTML).

Run it from the root of the content repository (the directory holding ``course.yml``), or pass ``--root``.

Usage:
  coursesync check
  MOODLE_TOKEN=... coursesync sync [--dry-run] [--include-drafts]
  coursesync build [--out build/course.md] [--section KEY]
"""

from __future__ import annotations

import argparse
import base64
import json
import os
import re
import sys
import unicodedata
import urllib.parse
import urllib.request
from dataclasses import dataclass, field
from pathlib import Path

import markdown
import yaml

from . import MIN_PLUGIN_VERSION, __version__

FRONT_MATTER = re.compile(r"\A---\s*\n(.*?)\n---\s*\n", re.S)
HTML_COMMENT = re.compile(r"<!--.*?-->", re.S)
COMPLETION_MODES = {"none", "manual", "view"}
SUBSECTION_SUFFIX = "--sub"
WS = "local_coursesync_"

DEFAULT_TEXTS = {
    "doc_title": "Documentació",
    "edit_footer": "Aquest contingut es genera automàticament des de <a href=\"{url}\">GitHub</a>. "
                   "No l'editis a Moodle.",
    "document_title": "{course}",
    "document_notice": "Document generat automàticament des de {repo}. "
                       "No l'editis: qualsevol canvi s'ha de fer al repositori.",
    "resources_heading": "Recursos",
}


def slugify(text: str) -> str:
    ascii_text = unicodedata.normalize("NFKD", text).encode("ascii", "ignore").decode()
    return re.sub(r"[^a-z0-9]+", "-", ascii_text.lower()).strip("-")[:40].strip("-")


# --------------------------------------------------------------------------- model

@dataclass
class Resource:
    key: str
    name: str
    url: str


@dataclass
class Page:
    root: Path
    path: Path
    id: str
    title: str
    order: int
    completion: str
    draft: bool
    body: str  # Markdown, without front matter
    doc_title: str
    resources: list[Resource] = field(default_factory=list)

    @property
    def relpath(self) -> str:
        return self.path.relative_to(self.root).as_posix()

    @property
    def subsection_id(self) -> str:
        return self.id + SUBSECTION_SUFFIX

    def resource_id(self, resource: Resource) -> str:
        return f"{self.id}--{resource.key}"


@dataclass
class Section:
    key: str
    position: int
    name: str
    summary_md: str
    pages: list[Page] = field(default_factory=list)


@dataclass
class Course:
    root: Path
    cfg: dict
    texts: dict

    @classmethod
    def load(cls, root: Path) -> "Course":
        cfg_path = root / "course.yml"
        if not cfg_path.is_file():
            raise SystemExit(f"{cfg_path} not found (run from the content repository or pass --root)")
        with open(cfg_path, encoding="utf-8") as fh:
            cfg = yaml.safe_load(fh) or {}
        for key in ("moodle_url", "idprefix", "sections"):
            if key not in cfg:
                raise SystemExit(f"course.yml is missing '{key}'")
        return cls(root=root, cfg=cfg, texts={**DEFAULT_TEXTS, **(cfg.get("texts") or {})})

    @property
    def name(self) -> str:
        return str(self.cfg.get("name", self.root.name))

    def parse_page(self, path: Path) -> Page:
        text = path.read_text(encoding="utf-8")
        m = FRONT_MATTER.match(text)
        if not m:
            raise ValueError(f"{path}: missing front matter")
        try:
            meta = yaml.safe_load(m.group(1)) or {}
        except yaml.YAMLError as exc:
            raise ValueError(f"{path}: invalid front matter: {exc}") from exc
        for key in ("id", "title", "order"):
            if key not in meta:
                raise ValueError(f"{path}: front matter is missing '{key}'")
        completion = meta.get("completion", "none")
        if completion not in COMPLETION_MODES:
            raise ValueError(f"{path}: completion must be one of {sorted(COMPLETION_MODES)}")
        resources = []
        for i, r in enumerate(meta.get("resources") or []):
            if not isinstance(r, dict) or not r.get("name") or not r.get("url"):
                raise ValueError(f"{path}: resources[{i}] needs 'name' and 'url'")
            resources.append(Resource(key=str(r.get("id") or slugify(str(r["name"]))), name=str(r["name"]),
                                      url=str(r["url"])))
        return Page(root=self.root, path=path, id=str(meta["id"]), title=str(meta["title"]),
                    order=int(meta["order"]), completion=completion, draft=bool(meta.get("draft", False)),
                    body=text[m.end():], resources=resources,
                    doc_title=str(meta.get("doc_title") or self.texts["doc_title"]))

    def sections(self, include_drafts: bool) -> list[Section]:
        sections = []
        for s in self.cfg["sections"]:
            # 'number' is accepted as an alias of 'position' (older course.yml files).
            position = int(s.get("position", s.get("number")))
            summary = s.get("summary", "")
            if s.get("summary_file"):
                summary = (self.root / s["summary_file"]).read_text(encoding="utf-8")
            section = Section(key=s["key"], position=position, name=s["name"], summary_md=summary)
            folder = self.root / s.get("dir", f"content/{s['key']}")
            if folder.is_dir():
                summary_name = Path(s["summary_file"]).name if s.get("summary_file") else None
                files = [p for p in sorted(folder.glob("*.md")) if p.name != summary_name]
                pages = [self.parse_page(p) for p in files]
                section.pages = sorted((p for p in pages if include_drafts or not p.draft), key=lambda p: p.order)
            sections.append(section)
        return sections


def check(course: Course, sections: list[Section]) -> list[str]:
    """Return a list of problems (empty if everything is fine)."""
    problems, seen, positions = [], {}, {}
    prefix = course.cfg["idprefix"]
    for section in sections:
        if section.position in positions:
            problems.append(f"course.yml: sections '{section.key}' and '{positions[section.position]}' "
                            f"share position {section.position}")
        positions[section.position] = section.key
        for page in section.pages:
            if not page.id.startswith(prefix):
                problems.append(f"{page.relpath}: id '{page.id}' must start with '{prefix}'")
            if not re.fullmatch(r"[A-Za-z0-9_-]+", page.id):
                problems.append(f"{page.relpath}: id '{page.id}' may only contain letters, digits, '-' and '_'")
            ids = [page.id]
            if page.resources:
                ids += [page.subsection_id] + [page.resource_id(r) for r in page.resources]
            for cmid in ids:
                if cmid in seen:
                    problems.append(f"{page.relpath}: duplicate id '{cmid}' (also in {seen[cmid]})")
                if len(cmid) > 100:
                    problems.append(f"{page.relpath}: id '{cmid}' is longer than 100 characters")
                seen[cmid] = page.relpath
            for r in page.resources:
                if not re.fullmatch(r"[a-z0-9-]+", r.key):
                    problems.append(f"{page.relpath}: resource id '{r.key}' may only contain a-z, 0-9 and '-'")
                if not re.match(r"https?://", r.url):
                    problems.append(f"{page.relpath}: resource '{r.name}' needs an http(s) url")
            for img in re.findall(r"!\[[^\]]*\]\(([^)\s]+)", page.body):
                if not re.match(r"https?://", img) and not (page.path.parent / img).resolve().is_file():
                    problems.append(f"{page.relpath}: image not found: {img}")
    return problems


# --------------------------------------------------------------------------- rendering

def render_html(md_text: str) -> str:
    md_text = HTML_COMMENT.sub("", md_text)
    return markdown.markdown(md_text, extensions=["fenced_code", "tables", "sane_lists", "attr_list"],
                             output_format="html5")


def render_page(course: Course, page: Page) -> tuple[str, list[dict]]:
    """Render a page to HTML, embedding local images as @@PLUGINFILE@@ files."""
    html = render_html(page.body)
    files: dict[str, bytes] = {}

    def repl(m: re.Match) -> str:
        src = m.group(2)
        if re.match(r"(https?:|data:|@@PLUGINFILE@@)", src):
            return m.group(0)
        local = (page.path.parent / urllib.parse.unquote(src)).resolve()
        name = local.name
        if name in files and files[name] != local.read_bytes():
            raise ValueError(f"{page.relpath}: two different images named {name}")
        files[name] = local.read_bytes()
        return f'{m.group(1)}@@PLUGINFILE@@/{urllib.parse.quote(name)}{m.group(3)}'

    html = re.sub(r'(<img[^>]*\ssrc=")([^"]+)(")', repl, html)
    if course.cfg.get("youtube_as_links", True):
        # Keep YouTube links as plain links: Moodle's media filter would embed them (and private videos fail).
        html = re.sub(r'<a href="(https?://(?:www\.)?(?:youtu\.be|youtube\.com)/[^"]*)"',
                      r'<a class="nomediaplugin" href="\1"', html)

    edit_url = course.cfg.get("edit_url")
    if edit_url:
        footer = course.texts["edit_footer"].format(url=f"{edit_url}{page.relpath}")
        html += f'\n<hr>\n<p class="small text-muted">{footer}</p>'
    payload = [{"filename": n, "content": base64.b64encode(b).decode()} for n, b in sorted(files.items())]
    return html, payload


# --------------------------------------------------------------------------- Moodle client

class Moodle:
    def __init__(self, url: str, token: str):
        self.endpoint = url.rstrip("/") + "/webservice/rest/server.php"
        self.token = token

    @staticmethod
    def _flatten(prefix: str, value, out: list):
        if isinstance(value, dict):
            for k, v in value.items():
                Moodle._flatten(f"{prefix}[{k}]", v, out)
        elif isinstance(value, (list, tuple)):
            for i, v in enumerate(value):
                Moodle._flatten(f"{prefix}[{i}]", v, out)
        elif isinstance(value, bool):
            out.append((prefix, "1" if value else "0"))
        else:
            out.append((prefix, str(value)))

    def call(self, function: str, **params):
        fields = [("wstoken", self.token), ("wsfunction", function), ("moodlewsrestformat", "json")]
        for k, v in params.items():
            self._flatten(k, v, fields)
        data = urllib.parse.urlencode(fields).encode()
        req = urllib.request.Request(self.endpoint, data=data, method="POST")
        with urllib.request.urlopen(req, timeout=120) as resp:
            result = json.loads(resp.read().decode() or "null")
        if isinstance(result, dict) and "exception" in result:
            raise RuntimeError(f"{function}: {result.get('errorcode')}: {result.get('message')} "
                               f"{result.get('debuginfo', '')}".strip())
        return result


# --------------------------------------------------------------------------- commands

def load_checked(args, include_drafts: bool) -> tuple[Course, list[Section]] | None:
    course = Course.load(Path(args.root).resolve())
    sections = course.sections(include_drafts)
    problems = check(course, sections)
    if problems:
        print("\n".join(problems), file=sys.stderr)
        return None
    return course, sections


def cmd_sync(args) -> int:
    loaded = load_checked(args, args.include_drafts)
    if not loaded:
        return 1
    course, sections = loaded
    cfg = course.cfg

    url = os.environ.get("MOODLE_URL") or cfg["moodle_url"]
    courseid = int(os.environ.get("MOODLE_COURSE_ID") or cfg.get("courseid") or 0)
    token = os.environ.get("MOODLE_TOKEN", "")
    if not courseid:
        print("courseid is not set (course.yml or MOODLE_COURSE_ID)", file=sys.stderr)
        return 1
    if not token and not args.dry_run:
        print("MOODLE_TOKEN is not set", file=sys.stderr)
        return 1
    moodle = Moodle(url, token)
    dry = args.dry_run

    if not dry:
        info = moodle.call(WS + "info")
        if info["version"] < MIN_PLUGIN_VERSION:
            print(f"local_coursesync {info['release']} ({info['version']}) is too old: coursesync {__version__} "
                  f"needs version {MIN_PLUGIN_VERSION} or later. Upgrade the plugin on the Moodle site.",
                  file=sys.stderr)
            return 1

    wanted = set()
    for section in sections:
        summary = render_html(section.summary_md) if section.summary_md else ""
        if dry:
            print(f"[dry-run] section {section.position} '{section.name}'")
            sectionnum = None
        else:
            res = moodle.call(WS + "ensure_section", courseid=courseid, position=section.position,
                              name=section.name, summary=summary)
            sectionnum = res["sectionnum"]
            print(f"section   {section.position} '{section.name}' number={sectionnum} "
                  f"created={res['created']} changed={res['changed']}")

        ids = []  # top-level activities of the section, in order
        for page in section.pages:
            html, files = render_page(course, page)
            wanted.add(page.id)
            if not page.resources:
                ids.append(page.id)
                if dry:
                    print(f"[dry-run] upsert {page.id:35} '{page.title}' "
                          f"({len(html)} B html, {len(files)} files, completion={page.completion})")
                    continue
                res = moodle.call(WS + "upsert_page", courseid=courseid, section=sectionnum, idnumber=page.id,
                                  name=page.title, content=html, intro="", completion=page.completion,
                                  visible=True, files=files)
                print(f"{res['status']:9} {page.id:35} cmid={res['cmid']}")
                continue

            # Page with resources: a subsection with the page and one URL activity per resource.
            ids.append(page.subsection_id)
            children = [page.id] + [page.resource_id(r) for r in page.resources]
            wanted.update([page.subsection_id] + children)
            if dry:
                print(f"[dry-run] subsection {page.subsection_id:31} '{page.title}'")
                print(f"[dry-run]   upsert {page.id:33} '{page.doc_title}' "
                      f"({len(html)} B html, {len(files)} files, completion={page.completion})")
                for r in page.resources:
                    print(f"[dry-run]   url    {page.resource_id(r):33} '{r.name}' -> {r.url}")
                continue
            sub = moodle.call(WS + "upsert_subsection", courseid=courseid, section=sectionnum,
                              idnumber=page.subsection_id, name=page.title, visible=True)
            print(f"{sub['status']:9} {page.subsection_id:35} cmid={sub['cmid']} section={sub['sectionnum']}")
            res = moodle.call(WS + "upsert_page", courseid=courseid, section=sub["sectionnum"], idnumber=page.id,
                              name=page.doc_title, content=html, intro="", completion=page.completion,
                              visible=True, files=files)
            print(f"{res['status']:9}   {page.id:33} cmid={res['cmid']}")
            for r in page.resources:
                res = moodle.call(WS + "upsert_url", courseid=courseid, section=sub["sectionnum"],
                                  idnumber=page.resource_id(r), name=r.name, externalurl=r.url, intro="",
                                  completion="none", visible=True)
                print(f"{res['status']:9}   {page.resource_id(r):33} cmid={res['cmid']}")
            res = moodle.call(WS + "order_section", courseid=courseid, section=sub["sectionnum"],
                              idnumbers=children)
            if res["moved"]:
                print(f"ordered     {page.subsection_id:33} moved={res['moved']}")

        if dry:
            print(f"[dry-run] order section {section.position}: {ids}")
            continue
        if not ids:
            continue  # nothing to order, and REST cannot send an empty list (the parameter would be missing)
        # Section numbers can shift when sections are created, so ask for the current one again.
        sectionnum = moodle.call(WS + "ensure_section", courseid=courseid, position=section.position,
                                 name=section.name, summary=summary)["sectionnum"]
        res = moodle.call(WS + "order_section", courseid=courseid, section=sectionnum, idnumbers=ids)
        if res["moved"]:
            print(f"ordered   section {section.position} moved={res['moved']}")

    if dry or cfg.get("orphans", "hide") == "keep":
        return 0
    for cm in moodle.call(WS + "list_managed", courseid=courseid, prefix=cfg["idprefix"]):
        if cm["idnumber"] not in wanted and cm["visible"]:
            moodle.call("core_course_edit_module", id=cm["cmid"], action="hide")
            print(f"hidden    {cm['idnumber']:35} cmid={cm['cmid']} (no longer in the repository)")
    return 0


def section_markdown(course: Course, section: Section, out: Path, top_level: int) -> str:
    """Markdown of one section: its pages, headings demoted below the section heading."""
    h = "#" * top_level
    parts = [f"{h} {section.name}\n\n{HTML_COMMENT.sub('', section.summary_md).strip()}\n"]
    for page in section.pages:
        body = HTML_COMMENT.sub("", page.body).strip()
        body = re.sub(r"^(#{1,5}) ", lambda m: "#" * (len(m.group(1)) + top_level) + " ", body, flags=re.M)
        rel = os.path.relpath(page.path.parent, out.parent)
        body = re.sub(r"(!\[[^\]]*\]\()(?!https?://)([^)\s]+)", lambda m: m.group(1) + f"{rel}/{m.group(2)}", body)
        if page.resources:
            links = "\n".join(f"- [{r.name}]({r.url})" for r in page.resources)
            body = f"**{course.texts['resources_heading']}**\n\n{links}\n\n{body}"
        parts.append(f"{h}# {page.title}\n\n{body}\n")
    return "\n".join(parts)


def cmd_build(args) -> int:
    """Write the course as Markdown for pandoc: all sections in one file, or a single section."""
    loaded = load_checked(args, include_drafts=False)
    if not loaded:
        return 1
    course, sections = loaded
    out = Path(args.out)
    out.parent.mkdir(parents=True, exist_ok=True)
    repo = course.cfg.get("repo_url", "")
    notice = course.texts["document_notice"].format(repo=repo) if repo else ""

    if args.section:
        matches = [s for s in sections if s.key == args.section]
        if not matches:
            print(f"unknown section '{args.section}'", file=sys.stderr)
            return 1
        section = matches[0]
        meta = {"title": section.name, "subtitle": course.name, "lang": course.cfg.get("lang", "ca")}
        body = section_markdown(course, section, out, top_level=1)
        # The section name is the document title: drop the duplicated top heading.
        body = body.split("\n", 1)[1].lstrip()
    else:
        meta = {"title": course.texts["document_title"].format(course=course.name),
                "lang": course.cfg.get("lang", "ca")}
        parts = []
        for section in sections:
            if section.position == 0:
                parts.append(HTML_COMMENT.sub("", section.summary_md).strip() + "\n")
                continue
            parts.append(section_markdown(course, section, out, top_level=1))
        body = "\n".join(parts)

    header = "---\n" + yaml.safe_dump(meta, allow_unicode=True, sort_keys=False) + "---\n"
    out.write_text(header + (f"\n> {notice}\n" if notice else "") + "\n" + body, encoding="utf-8")
    print(f"written {out}")
    return 0


def cmd_check(args) -> int:
    if not load_checked(args, include_drafts=True):
        return 1
    print("ok")
    return 0


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(prog="coursesync", description=__doc__,
                                     formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument("--version", action="version", version=f"coursesync {__version__}")
    parser.add_argument("--root", default=".", help="content repository root (where course.yml is)")
    sub = parser.add_subparsers(dest="cmd", required=True)
    p = sub.add_parser("sync", help="publish to Moodle")
    p.add_argument("--dry-run", action="store_true")
    p.add_argument("--include-drafts", action="store_true")
    p = sub.add_parser("build", help="write Markdown for pandoc")
    p.add_argument("--out", default="build/course.md")
    p.add_argument("--section", help="only this section (its key), e.g. to render one PDF per section")
    sub.add_parser("check", help="validate the content")
    args = parser.parse_args(argv)
    return {"sync": cmd_sync, "build": cmd_build, "check": cmd_check}[args.cmd](args)


if __name__ == "__main__":
    sys.exit(main())
