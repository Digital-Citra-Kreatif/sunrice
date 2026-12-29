import { a as u, t, j as e, r as h } from "./admin-CgWz22NU.js";
import { c as $, u as a, _ as y } from "./ui-BzV6lfEf.js";
import { F as R } from "./FieldError-B1LaQOh6.js";
import { C as N } from "./check-Cvm5ZpBE.js";
import { U as B, S as z, M as A } from "./undo-2-B1yF9-es.js";
import { T as v } from "./trash-Djw7mwln.js";
import { R as T } from "./rotate-ccw-BxpZ9siY.js";
import { E } from "./external-link-Mqd1ZxLN.js";
import { P as U } from "./pencil-BROVvpkc.js";
const P = {
  name: "message-square",
  size: 24,
  node: [
    [
      "path",
      {
        d: "M22 17a2 2 0 0 1-2 2H6.828a2 2 0 0 0-1.414.586l-2.202 2.202A.71.71 0 0 1 2 21.286V5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2z",
        key: "18887p"
      }
    ]
  ]
};
P.node;
const M = $(P), H = () => [
  { value: "all", label: t("All") },
  { value: "pending", label: t("Pending") },
  { value: "approved", label: t("Approved") },
  { value: "spam", label: t("Spam") },
  { value: "trashed", label: t("Trash") }
], I = (l) => ({ pending: t("Pending"), approved: t("Approved"), spam: t("Spam") })[l];
function X({ tab: l, counts: o, filters: c, collections: p, comments: n, can: d, errors: f = {} }) {
  a.useBreadcrumbs([{ label: t("Comments"), href: u("cms/comments") }]);
  const [i, x] = y.useState([]), [m, C] = y.useState(null), [k, _] = a.useConfirm(), j = (s) => {
    const r = { status: l, search: c.search, collection: c.collection, ...s };
    h.router.get(u("cms/comments"), {
      ...r.status !== "all" ? { status: r.status } : {},
      ...r.search ? { search: r.search } : {},
      ...r.collection ? { collection: r.collection } : {},
      ...c.entry ? { entry: c.entry } : {}
    }, { preserveState: !0, replace: !0, onSuccess: () => x([]) });
  }, S = (s, r = {}) => h.router.post(u(s), r, { preserveScroll: !0, onSuccess: () => x([]) }), b = (s, r) => S(`cms/comments/${s.id}/status`, { status: r }), g = (s) => {
    const r = () => S("cms/comments/bulk", { action: s, ids: i });
    s === "delete" ? k(i.length === 1 ? t("Permanently delete 1 comment? This can't be undone.") : t("Permanently delete :count comments? This can't be undone.", { count: i.length }), r, { label: t("Permanently delete"), destructive: !0 }) : r();
  }, F = n.data.length > 0 && i.length === n.data.length;
  return /* @__PURE__ */ e.jsxs("div", { className: "cms:flex cms:flex-col cms:gap-6", children: [
    /* @__PURE__ */ e.jsx(h.Head, { title: t("Comments") }),
    /* @__PURE__ */ e.jsx(a.PageHeader, { title: l === "trashed" ? /* @__PURE__ */ e.jsx(a.TrashTitle, { children: t("Comments") }) : t("Comments") }),
    l === "trashed" && /* @__PURE__ */ e.jsx(a.TrashBanner, { items: t("comments"), onBack: () => j({ status: "all" }) }),
    /* @__PURE__ */ e.jsxs("div", { className: "cms:flex cms:flex-wrap cms:items-center cms:gap-2", children: [
      /* @__PURE__ */ e.jsx(a.SearchInput, { value: c.search, onSearch: (s) => j({ search: s }), placeholder: t("Search text, name or email"), "aria-label": t("Search comments") }),
      p.length > 1 && /* @__PURE__ */ e.jsxs(a.Select, { value: c.collection ?? "all", onValueChange: (s) => j({ collection: s === "all" ? null : s }), children: [
        /* @__PURE__ */ e.jsx(a.SelectTrigger, { className: "cms:w-48", "aria-label": t("Collection"), children: /* @__PURE__ */ e.jsx(a.SelectValue, {}) }),
        /* @__PURE__ */ e.jsxs(a.SelectContent, { children: [
          /* @__PURE__ */ e.jsx(a.SelectItem, { value: "all", children: t("Every collection") }),
          p.map((s) => /* @__PURE__ */ e.jsx(a.SelectItem, { value: s.handle, children: s.title }, s.handle))
        ] })
      ] })
    ] }),
    c.entry !== null && /* @__PURE__ */ e.jsxs("p", { className: "cms:text-sm cms:text-muted-foreground", children: [
      t("Comments on one entry."),
      " ",
      /* @__PURE__ */ e.jsx("button", { type: "button", className: "cms:underline cms:underline-offset-4", onClick: () => h.router.get(u("cms/comments")), children: t("Show all") })
    ] }),
    /* @__PURE__ */ e.jsx(a.Tabs, { value: l, onValueChange: (s) => j({ status: s }), children: /* @__PURE__ */ e.jsx(a.TabsList, { className: "cms:h-auto cms:flex-wrap cms:justify-start", children: H().map((s) => /* @__PURE__ */ e.jsxs(a.TabsTrigger, { value: s.value, title: s.value === "all" ? t("Everything but the trash") : void 0, children: [
      s.label,
      " ",
      /* @__PURE__ */ e.jsx("span", { className: "cms:ml-1 cms:text-muted-foreground", children: o[s.value] })
    ] }, s.value)) }) }),
    i.length > 0 && /* @__PURE__ */ e.jsxs("div", { className: "cms:flex cms:flex-wrap cms:items-center cms:gap-2 cms:text-sm", role: "toolbar", "aria-label": t("With the selected comments"), children: [
      /* @__PURE__ */ e.jsx("span", { className: "cms:text-muted-foreground", children: t(":count selected", { count: i.length }) }),
      d.moderate && l !== "trashed" && /* @__PURE__ */ e.jsxs(e.Fragment, { children: [
        /* @__PURE__ */ e.jsxs(a.Button, { size: "sm", variant: "outline", onClick: () => g("approve"), children: [
          /* @__PURE__ */ e.jsx(N, {}),
          " ",
          t("Approve")
        ] }),
        /* @__PURE__ */ e.jsxs(a.Button, { size: "sm", variant: "outline", onClick: () => g("unapprove"), children: [
          /* @__PURE__ */ e.jsx(B, {}),
          " ",
          t("Unapprove")
        ] }),
        /* @__PURE__ */ e.jsxs(a.Button, { size: "sm", variant: "outline", onClick: () => g("spam"), children: [
          /* @__PURE__ */ e.jsx(z, {}),
          " ",
          t("Spam")
        ] })
      ] }),
      d.delete && l !== "trashed" && /* @__PURE__ */ e.jsxs(a.Button, { size: "sm", variant: "outline", onClick: () => g("trash"), children: [
        /* @__PURE__ */ e.jsx(v, {}),
        " ",
        t("Move to trash")
      ] }),
      d.delete && l === "trashed" && /* @__PURE__ */ e.jsxs(e.Fragment, { children: [
        /* @__PURE__ */ e.jsxs(a.Button, { size: "sm", variant: "outline", onClick: () => g("restore"), children: [
          /* @__PURE__ */ e.jsx(T, {}),
          " ",
          t("Restore")
        ] }),
        /* @__PURE__ */ e.jsxs(a.Button, { size: "sm", variant: "destructive", onClick: () => g("delete"), children: [
          /* @__PURE__ */ e.jsx(v, {}),
          " ",
          t("Permanently delete")
        ] })
      ] })
    ] }),
    n.data.length === 0 ? /* @__PURE__ */ e.jsxs(a.Card, { className: "cms:items-center cms:gap-3 cms:px-6 cms:py-16 cms:text-center cms:text-sm cms:text-muted-foreground", children: [
      /* @__PURE__ */ e.jsx("span", { className: "cms:grid cms:size-10 cms:place-items-center cms:rounded-full cms:bg-muted", children: /* @__PURE__ */ e.jsx(M, { className: "cms:size-4" }) }),
      c.search || c.collection ? /* @__PURE__ */ e.jsx(a.NothingMatches, { onClear: () => j({ search: "", collection: null }) }) : /* @__PURE__ */ e.jsx("p", { children: l === "trashed" ? t("The trash is empty.") : t("No comments here.") }),
      l !== "trashed" && /* @__PURE__ */ e.jsx(a.TrashHint, { count: o.trashed ?? 0, onShow: () => j({ status: "trashed" }) })
    ] }) : /* @__PURE__ */ e.jsxs(a.Card, { className: "cms:gap-0 cms:overflow-hidden cms:p-0", children: [
      /* @__PURE__ */ e.jsxs("div", { className: "cms:divide-y", children: [
        /* @__PURE__ */ e.jsxs("div", { className: "cms:flex cms:items-center cms:gap-3 cms:px-4 cms:py-2 cms:text-sm cms:text-muted-foreground", children: [
          /* @__PURE__ */ e.jsx(a.Checkbox, { checked: F, "aria-label": t("Select all"), onCheckedChange: (s) => x(s ? n.data.map((r) => r.id) : []) }),
          /* @__PURE__ */ e.jsx("span", { "aria-hidden": "true", children: t("Select all") })
        ] }),
        n.data.map((s) => /* @__PURE__ */ e.jsxs("article", { className: "cms:flex cms:gap-3 cms:px-4 cms:py-4", "aria-labelledby": `comment-${s.id}-author`, children: [
          /* @__PURE__ */ e.jsx(
            a.Checkbox,
            {
              checked: i.includes(s.id),
              "aria-label": t("Select :author's comment", { author: s.author }),
              onCheckedChange: (r) => x(r ? [...i, s.id] : i.filter((D) => D !== s.id))
            }
          ),
          /* @__PURE__ */ e.jsxs("div", { className: "cms:flex cms:min-w-0 cms:flex-1 cms:flex-col cms:gap-2", children: [
            /* @__PURE__ */ e.jsxs("div", { className: "cms:flex cms:flex-wrap cms:items-center cms:gap-x-3 cms:gap-y-1 cms:text-sm", children: [
              /* @__PURE__ */ e.jsx("span", { id: `comment-${s.id}-author`, className: "cms:font-medium", children: s.author }),
              s.email && /* @__PURE__ */ e.jsx("span", { className: "cms:text-muted-foreground", children: s.email }),
              s.member && /* @__PURE__ */ e.jsx(a.Badge, { variant: "outline", children: t("Signed in") }),
              !s.trashed && /* @__PURE__ */ e.jsx(a.Badge, { variant: s.status === "approved" ? "success" : s.status === "spam" ? "destructive" : "warning", children: I(s.status) }),
              /* @__PURE__ */ e.jsxs("span", { className: "cms:text-muted-foreground", children: [
                a.formatDateTime(s.createdAt),
                " · ",
                s.locale.toUpperCase()
              ] })
            ] }),
            /* @__PURE__ */ e.jsxs("p", { className: "cms:text-sm cms:text-muted-foreground", children: [
              t("On"),
              " ",
              s.entry.url ? /* @__PURE__ */ e.jsxs("a", { href: s.entry.url, target: "_blank", rel: "noreferrer", className: "cms:underline-offset-4 cms:hover:underline", children: [
                s.entry.title,
                " ",
                /* @__PURE__ */ e.jsx(E, { className: "cms:inline cms:size-3" })
              ] }) : s.entry.title,
              s.parent && /* @__PURE__ */ e.jsxs(e.Fragment, { children: [
                " · ",
                t("replying to :author: “:excerpt”", { author: s.parent.author, excerpt: s.parent.excerpt })
              ] })
            ] }),
            /* @__PURE__ */ e.jsx("p", { className: "cms:whitespace-pre-wrap cms:break-words", children: s.body }),
            /* @__PURE__ */ e.jsxs("div", { className: "cms:flex cms:flex-wrap cms:gap-1", children: [
              d.moderate && !s.trashed && /* @__PURE__ */ e.jsxs(e.Fragment, { children: [
                s.status !== "approved" && /* @__PURE__ */ e.jsxs(a.Button, { size: "sm", variant: "ghost", onClick: () => b(s, "approved"), children: [
                  /* @__PURE__ */ e.jsx(N, {}),
                  " ",
                  t("Approve")
                ] }),
                s.status === "approved" && /* @__PURE__ */ e.jsxs(a.Button, { size: "sm", variant: "ghost", onClick: () => b(s, "pending"), children: [
                  /* @__PURE__ */ e.jsx(B, {}),
                  " ",
                  t("Unapprove")
                ] }),
                s.status !== "spam" && /* @__PURE__ */ e.jsxs(a.Button, { size: "sm", variant: "ghost", onClick: () => b(s, "spam"), children: [
                  /* @__PURE__ */ e.jsx(z, {}),
                  " ",
                  t("Spam")
                ] }),
                s.status !== "spam" && /* @__PURE__ */ e.jsxs(a.Button, { size: "sm", variant: "ghost", onClick: () => C({ row: s, mode: "reply" }), children: [
                  /* @__PURE__ */ e.jsx(A, {}),
                  " ",
                  t("Reply")
                ] }),
                /* @__PURE__ */ e.jsxs(a.Button, { size: "sm", variant: "ghost", onClick: () => C({ row: s, mode: "edit" }), children: [
                  /* @__PURE__ */ e.jsx(U, {}),
                  " ",
                  t("Edit")
                ] })
              ] }),
              d.delete && !s.trashed && /* @__PURE__ */ e.jsxs(a.Button, { size: "sm", variant: "ghost", onClick: () => h.router.delete(u(`cms/comments/${s.id}`), { preserveScroll: !0 }), children: [
                /* @__PURE__ */ e.jsx(v, {}),
                " ",
                t("Move to trash")
              ] }),
              d.delete && s.trashed && /* @__PURE__ */ e.jsxs(e.Fragment, { children: [
                /* @__PURE__ */ e.jsxs(a.Button, { size: "sm", variant: "ghost", onClick: () => S(`cms/comments/${s.id}/restore`), children: [
                  /* @__PURE__ */ e.jsx(T, {}),
                  " ",
                  t("Restore")
                ] }),
                /* @__PURE__ */ e.jsxs(a.Button, { size: "sm", variant: "ghost", onClick: () => k(
                  t("Permanently delete this comment? Replies to it stay."),
                  () => h.router.delete(u(`cms/comments/${s.id}/force`), { preserveScroll: !0 }),
                  { label: t("Permanently delete"), destructive: !0 }
                ), children: [
                  /* @__PURE__ */ e.jsx(v, {}),
                  " ",
                  t("Permanently delete")
                ] })
              ] })
            ] })
          ] })
        ] }, s.id))
      ] }),
      /* @__PURE__ */ e.jsx(a.ListFooter, { from: n.from, to: n.to, total: n.total, page: n.current_page, pages: n.last_page, prevUrl: n.prev_page_url, nextUrl: n.next_page_url })
    ] }),
    m && /* @__PURE__ */ e.jsx(L, { row: m.row, mode: m.mode, error: f.body, onClose: () => C(null) }, `${m.mode}-${m.row.id}`),
    _
  ] });
}
function L({ row: l, mode: o, error: c, onClose: p }) {
  const [n, d] = y.useState(o === "edit" ? l.body : ""), [f, i] = y.useState(!1), x = () => {
    i(!0);
    const m = { preserveScroll: !0, onSuccess: p, onFinish: () => i(!1) };
    o === "reply" ? h.router.post(u(`cms/comments/${l.id}/reply`), { body: n }, m) : h.router.put(u(`cms/comments/${l.id}`), { body: n }, m);
  };
  return /* @__PURE__ */ e.jsx(a.Dialog, { open: !0, onOpenChange: (m) => !m && p(), children: /* @__PURE__ */ e.jsxs(a.DialogContent, { children: [
    /* @__PURE__ */ e.jsxs(a.DialogHeader, { children: [
      /* @__PURE__ */ e.jsx(a.DialogTitle, { children: o === "reply" ? t("Reply to :author", { author: l.author }) : t("Edit :author's comment", { author: l.author }) }),
      /* @__PURE__ */ e.jsx(a.DialogDescription, { children: o === "reply" ? l.status === "pending" ? t("Your reply is published at once, and approves this comment.") : t("Your reply is published at once, under your name.") : t("Fix a typo or remove a link.") })
    ] }),
    o === "reply" && /* @__PURE__ */ e.jsx("p", { className: "cms:max-h-32 cms:overflow-auto cms:whitespace-pre-wrap cms:text-sm cms:text-muted-foreground", children: l.body }),
    /* @__PURE__ */ e.jsx(
      a.Textarea,
      {
        "aria-label": o === "reply" ? t("Your reply") : t("Comment"),
        rows: 5,
        value: n,
        "aria-invalid": c !== void 0,
        onChange: (m) => d(m.target.value)
      }
    ),
    /* @__PURE__ */ e.jsx(R, { message: c }),
    /* @__PURE__ */ e.jsxs(a.DialogFooter, { children: [
      /* @__PURE__ */ e.jsx(a.Button, { type: "button", variant: "outline", onClick: p, children: t("Cancel") }),
      /* @__PURE__ */ e.jsx(a.Button, { type: "button", disabled: n.trim() === "" || f, onClick: x, children: o === "reply" ? t("Post reply") : t("Save") })
    ] })
  ] }) });
}
export {
  X as default
};
