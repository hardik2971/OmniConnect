/*
 * Website chat widget. Add to any page:
 *   <script src="https://API_HOST/widget/v1/loader.js" data-widget-key="wgt_..." async></script>
 * Everything is drawn inside a shadow root, so the page's styles and the widget's don't affect each other.
 * Text from the server is only ever written with textContent.
 */
(function () {
  "use strict"
  var script = document.currentScript
  if (!script) return
  var key = script.getAttribute("data-widget-key") || ""
  var preview = script.hasAttribute("data-preview")
  var base = script.getAttribute("data-api-url") || script.src.replace(/\/widget\/v1\/loader\.js.*$/, "")
  var api = base + "/api/v1/widget/" + encodeURIComponent(key)
  if (!preview && (!/^wgt_[A-Za-z0-9]+$/.test(key) || window.__omniWidget)) return
  window.__omniWidget = true

  var STORE = "omni-chat-" + key
  var state = { token: null, seen: null, sent: false }
  try {
    state = Object.assign(state, JSON.parse(localStorage.getItem(STORE) || "{}"))
  } catch (e) {}
  function save() {
    if (preview) return
    try {
      localStorage.setItem(STORE, JSON.stringify(state))
    } catch (e) {}
  }

  var config = null
  var messages = []
  var profile = {}
  var open = false
  var blocked = false
  var timer = null
  var root, els = {}

  // ── Server ─────────────────────────────────────────────────────────────────

  function call(method, path, body) {
    var headers = { Accept: "application/json" }
    if (state.token) headers["X-Visitor-Token"] = state.token
    var form = typeof FormData !== "undefined" && body instanceof FormData
    if (body && !form) headers["Content-Type"] = "application/json"
    return fetch(api + path, { method: method, headers: headers, credentials: "omit", body: body ? (form ? body : JSON.stringify(body)) : undefined }).then(function (r) {
      return r
        .json()
        .catch(function () {
          return {}
        })
        .then(function (j) {
          if (r.ok) return j.data
          var e = new Error(j.message || "Something went wrong. Please try again.")
          e.status = r.status
          throw e
        })
    })
  }

  /** The visitor's session; asked for once, the first time it is needed. */
  var sessionCall = null
  function session() {
    if (state.token) return Promise.resolve()
    if (!sessionCall)
      sessionCall = call("POST", "/session", { page_url: location.href }).then(
        function (d) {
          state.token = d.token
          sessionCall = null
          save()
        },
        function (e) {
          sessionCall = null
          throw e
        },
      )
    return sessionCall
  }

  /** Runs a call with a session; a session the server no longer knows is replaced once. */
  function withSession(fn) {
    return session()
      .then(fn)
      .catch(function (e) {
        if (e.status !== 401) throw e
        state = { token: null, seen: null, sent: false }
        messages = []
        save()
        return session().then(fn)
      })
  }

  // ── Building blocks ────────────────────────────────────────────────────────

  function el(tag, props, children) {
    var n = document.createElement(tag)
    for (var k in props || {}) {
      if (k === "class") n.className = props[k]
      else if (k === "text") n.textContent = props[k]
      else if (k.slice(0, 2) === "on") n.addEventListener(k.slice(2), props[k])
      else if (props[k] !== null && props[k] !== undefined && props[k] !== false) n.setAttribute(k, props[k] === true ? "" : props[k])
    }
    ;(children || []).forEach(function (c) {
      if (c) n.appendChild(c)
    })
    return n
  }

  var ICONS = {
    chat: "M21 11.5a8.4 8.4 0 0 1-12.4 7.4L3 21l2.1-5.6A8.4 8.4 0 1 1 21 11.5z",
    close: "M18 6 6 18M6 6l12 12",
    send: "M22 2 11 13M22 2l-7 20-4-9-9-4 20-7z",
    clip: "M21.4 11.1 12.2 20.3a6 6 0 0 1-8.5-8.5l9.2-9.2a4 4 0 0 1 5.7 5.7l-9.2 9.2a2 2 0 0 1-2.8-2.8l8.5-8.5",
  }
  function icon(name) {
    var ns = "http://www.w3.org/2000/svg"
    var svg = document.createElementNS(ns, "svg")
    svg.setAttribute("viewBox", "0 0 24 24")
    svg.setAttribute("aria-hidden", "true")
    var p = document.createElementNS(ns, "path")
    p.setAttribute("d", ICONS[name])
    svg.appendChild(p)
    return svg
  }

  function safeUrl(u) {
    return /^https?:\/\//i.test(u || "") ? u : null
  }

  /** Black or white text, whichever is easier to read on the colour (WCAG contrast). */
  function textOn(hex) {
    var c = [1, 3, 5].map(function (i) {
      var v = parseInt(hex.slice(i, i + 2), 16) / 255
      return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4)
    })
    return 1.05 / (0.2126 * c[0] + 0.7152 * c[1] + 0.0722 * c[2] + 0.05) >= 4.5 ? "#ffffff" : "#101413"
  }

  var CSS =
    ":host{all:initial}*{box-sizing:border-box;margin:0}" +
    ".w{--accent:#0E7C66;--on:#fff;font:15px/1.45 system-ui,-apple-system,'Segoe UI',Roboto,sans-serif;color:#16201d;position:fixed;bottom:20px;z-index:2147483000}" +
    ".w.right{right:20px}.w.left{left:20px}" +
    "button,input,textarea{font:inherit;color:inherit}button{cursor:pointer;border:0;background:none;padding:0}" +
    "svg{width:22px;height:22px;fill:none;stroke:currentColor;stroke-width:2;stroke-linecap:round;stroke-linejoin:round;flex:none}" +
    "button:focus-visible,a:focus-visible,input:focus-visible,textarea:focus-visible{outline:3px solid var(--accent);outline-offset:2px}" +
    ".launch{display:flex;align-items:center;justify-content:center;gap:10px;height:60px;width:60px;background:var(--accent);color:var(--on);box-shadow:0 6px 20px rgba(0,0,0,.22);position:relative;transition:transform .15s}" +
    ".launch:hover{transform:translateY(-2px)}.launch img{width:30px;height:30px;object-fit:contain}" +
    ".launch.circle{border-radius:50%}.launch.rounded{border-radius:18px}.launch.square{border-radius:4px}.launch.pill{width:auto;height:52px;padding:0 22px 0 18px;border-radius:26px;font-weight:600}" +
    ".badge{position:absolute;top:-4px;right:-4px;min-width:22px;height:22px;padding:0 6px;border-radius:11px;background:#c62828;color:#fff;font-size:12px;font-weight:700;display:flex;align-items:center;justify-content:center}" +
    ".panel{position:absolute;bottom:76px;width:372px;height:min(600px,calc(100vh - 120px));display:flex;flex-direction:column;background:#fff;border-radius:16px;overflow:hidden;box-shadow:0 12px 44px rgba(0,0,0,.24)}" +
    ".right .panel{right:0}.left .panel{left:0}[hidden]{display:none!important}" +
    ".head{display:flex;align-items:center;gap:12px;padding:14px 12px 14px 16px;background:var(--accent);color:var(--on)}.head img{width:40px;height:40px;border-radius:50%;object-fit:cover;background:#fff}" +
    ".head div{flex:1;min-width:0}.head strong{display:block;font-size:16px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}.head span{display:block;font-size:13px;opacity:.92}" +
    ".x{width:40px;height:40px;border-radius:10px;display:flex;align-items:center;justify-content:center}" +
    ".log{flex:1;overflow-y:auto;padding:16px;display:flex;flex-direction:column;gap:8px;background:#f4f7f6}" +
    ".m{max-width:82%;padding:9px 13px;border-radius:14px;white-space:pre-wrap;overflow-wrap:anywhere}.m.team{align-self:flex-start;background:#fff;border:1px solid #dde5e2;border-bottom-left-radius:4px}" +
    ".m.visitor{align-self:flex-end;background:var(--accent);color:var(--on);border-bottom-right-radius:4px}.m.wait{opacity:.6}.m a{color:inherit}.m img{display:block;max-width:100%;border-radius:8px}.m video,.m audio{max-width:100%}" +
    ".m small{display:block;font-size:12px;font-weight:600;color:#52615c;margin-bottom:2px}.day{align-self:center;font-size:12px;color:#52615c;padding:4px 0}" +
    ".opts{display:flex;flex-wrap:wrap;gap:8px}.opts button{border:1px solid var(--accent);border-radius:18px;padding:8px 14px;background:#fff;color:#16201d}" +
    ".err{font-size:13px;color:#a32020;padding:0 16px 8px;background:#f4f7f6}.err button{text-decoration:underline;font-weight:600}" +
    ".form{display:flex;align-items:flex-end;gap:4px;padding:10px;border-top:1px solid #dde5e2}.form textarea{flex:1;min-width:0;resize:none;border:1px solid #c7d2ce;border-radius:12px;padding:10px 12px;max-height:120px;background:#fff}" +
    ".form button{width:42px;height:42px;border-radius:12px;display:flex;align-items:center;justify-content:center;color:#52615c}.form .go{background:var(--accent);color:var(--on)}.form button:disabled{opacity:.5;cursor:default}" +
    ".ask{flex:1;overflow-y:auto;padding:20px;display:flex;flex-direction:column;gap:14px;background:#f4f7f6}.ask label{display:flex;flex-direction:column;gap:5px;font-weight:600;font-size:14px}.ask input{border:1px solid #c7d2ce;border-radius:10px;padding:11px 12px;background:#fff;font-weight:400;font-size:15px}" +
    ".ask .start{background:var(--accent);color:var(--on);border-radius:12px;padding:12px;font-weight:600}" +
    "@media (max-width:480px){.w.open{inset:0}.w.open .panel{position:static;width:100%;height:100%;border-radius:0}.w.open .launch{display:none}.form textarea,.ask input{font-size:16px}}" +
    "@media (prefers-reduced-motion:reduce){.launch{transition:none}}"

  // ── Drawing ────────────────────────────────────────────────────────────────

  function build() {
    if (els.host) els.host.remove()
    els.host = el("div", { id: "omni-chat-widget" })
    root = els.host.attachShadow({ mode: "open" })
    root.appendChild(el("style", { text: CSS }))
    var accent = /^#[0-9a-f]{6}$/i.test(config.accent_color) ? config.accent_color : "#0E7C66"
    els.wrap = el("div", { class: "w " + (config.position === "left" ? "left" : "right") })
    els.wrap.style.setProperty("--accent", accent)
    els.wrap.style.setProperty("--on", textOn(accent))

    var title = config.title || config.business_name || "Chat"
    var picture = safeUrl(config.icon_url)
    els.badge = el("span", { class: "badge", hidden: true })
    els.launch = el("button", { class: "launch " + config.shape, type: "button", "aria-label": config.button_text || "Open chat", "aria-expanded": "false", onclick: toggle }, [
      picture ? el("img", { src: picture, alt: "" }) : icon("chat"),
      config.shape === "pill" ? el("span", { text: config.button_text || "Chat with us" }) : null,
      els.badge,
    ])

    els.log = el("div", { class: "log", role: "log", "aria-live": "polite" })
    els.error = el("div", { class: "err", role: "alert", hidden: true })
    els.input = el("textarea", {
      rows: "1", placeholder: "Type a message", "aria-label": "Message", maxlength: "4000",
      oninput: function () {
        els.input.style.height = "auto"
        els.input.style.height = Math.min(els.input.scrollHeight + 2, 120) + "px"
      },
      onkeydown: function (e) {
        if (e.key === "Enter" && !e.shiftKey && !e.isComposing) {
          e.preventDefault()
          sendText()
        }
      },
    })
    els.file = el("input", { type: "file", hidden: true, accept: "image/*,video/mp4,audio/*,.pdf,.doc,.docx,.xls,.xlsx,.csv,.txt", onchange: sendFile })
    els.form = el("form", { class: "form", onsubmit: function (e) { e.preventDefault(); sendText() } }, [
      config.allow_files ? el("button", { type: "button", "aria-label": "Attach a file", onclick: function () { els.file.click() } }, [icon("clip")]) : null,
      els.file,
      els.input,
      el("button", { class: "go", type: "submit", "aria-label": "Send" }, [icon("send")]),
    ])
    els.ask = el("form", { class: "ask", novalidate: true, onsubmit: saveProfile })
    els.panel = el("div", { class: "panel", role: "dialog", "aria-label": title, hidden: true, onkeydown: function (e) { if (e.key === "Escape") toggle() } }, [
      el("div", { class: "head" }, [
        safeUrl(config.avatar_url) ? el("img", { src: config.avatar_url, alt: "" }) : null,
        el("div", {}, [el("strong", { text: title }), el("span", { text: config.is_open === false ? "We're away now. Leave a message and we'll reply." : config.subtitle || "" })]),
        el("button", { class: "x", type: "button", "aria-label": "Close chat", onclick: toggle }, [icon("close")]),
      ]),
      els.ask, els.log, els.error, els.form,
    ])
    els.wrap.appendChild(els.panel)
    els.wrap.appendChild(els.launch)
    root.appendChild(els.wrap)
    document.body.appendChild(els.host)
    applyOpen()
  }

  function applyOpen() {
    els.panel.hidden = !open
    els.wrap.classList.toggle("open", open)
    els.launch.setAttribute("aria-expanded", String(open))
    if (open) {
      showBody()
      markSeen()
    }
  }

  var FIELDS = [["name", "Your name", "text", "name"], ["email", "Email", "email", "email"], ["phone", "Phone number", "tel", "tel"]]
  function asked() {
    return FIELDS.filter(function (f) { return config["ask_" + f[0]] !== "off" })
  }
  function needsForm() {
    if (state.sent || state.asked || messages.length) return false
    return asked().length > 0
  }

  function showBody() {
    var form = needsForm()
    els.ask.hidden = !form
    els.log.hidden = els.form.hidden = form
    if (form && !els.ask.firstChild) {
      els.ask.appendChild(el("p", { text: "Tell us who you are, so we can help you faster." }))
      asked().forEach(function (f) {
        var must = config["ask_" + f[0]] === "required"
        els.ask.appendChild(el("label", {}, [
          el("span", { text: f[1] + (must ? "" : " (optional)") }),
          el("input", { name: f[0], type: f[2], autocomplete: f[3], maxlength: f[0] === "phone" ? "32" : "100", required: must }),
        ]))
      })
      els.askError = el("p", { class: "err", role: "alert", hidden: true })
      els.ask.appendChild(els.askError)
      els.ask.appendChild(el("button", { class: "start", type: "submit", text: "Start chat" }))
    }
    if (!form) draw()
  }

  function saveProfile(e) {
    e.preventDefault()
    var data = {}
    var bad = null
    Array.prototype.forEach.call(els.ask.querySelectorAll("input"), function (i) {
      i.value = i.value.trim()
      if (!i.checkValidity() && !bad) bad = i
      if (i.value) data[i.name] = i.value
    })
    els.askError.hidden = !bad
    if (bad) {
      els.askError.textContent = bad.value ? "Check your " + bad.name + "." : "Fill in your " + bad.name + " to start."
      bad.focus()
      return
    }
    function go() {
      state.asked = true
      save()
      showBody()
      els.input.focus()
    }
    if (preview || !Object.keys(data).length) return go()
    withSession(function () { return call("POST", "/profile", data) }).then(go, function (err) {
      els.askError.hidden = false
      els.askError.textContent = err.message
    })
  }

  function dayOf(iso) {
    var d = new Date(iso)
    return d.toDateString() === new Date().toDateString() ? "Today" : d.toLocaleDateString(undefined, { day: "numeric", month: "short" })
  }

  function draw() {
    var stick = els.log.scrollHeight - els.log.scrollTop - els.log.clientHeight < 60 || !els.log.childNodes.length
    els.log.textContent = ""
    var day = null
    if (!messages.length) els.log.appendChild(el("div", { class: "m team", text: config.subtitle || "How can we help?" }))
    messages.forEach(function (m, i) {
      var d = dayOf(m.created_at)
      if (d !== day) els.log.appendChild(el("div", { class: "day", text: (day = d) }))
      var box = el("div", { class: "m " + m.from + (m.waiting ? " wait" : "") }, [m.name ? el("small", { text: m.name }) : null])
      var url = m.media && safeUrl(m.media.url)
      if (url) {
        var label = m.media.file_name || "Open file"
        if (m.type === "image" || m.type === "sticker") box.appendChild(el("a", { href: url, target: "_blank", rel: "noopener" }, [el("img", { src: url, alt: m.text || "Picture" })]))
        else if (m.type === "audio" || m.type === "video") box.appendChild(el(m.type, { src: url, controls: true, preload: "metadata" }))
        else box.appendChild(el("a", { href: url, target: "_blank", rel: "noopener", text: label }))
      }
      if (m.text) box.appendChild(el("span", { text: m.text }))
      if (box.childNodes.length) els.log.appendChild(box)
      if (m.options && m.options.length && i === messages.length - 1)
        els.log.appendChild(el("div", { class: "opts" }, m.options.map(function (o) {
          return el("button", { type: "button", text: o.title, onclick: function () { deliver({ option: o }, o.title) } })
        })))
    })
    els.form.hidden = blocked
    if (stick) els.log.scrollTop = els.log.scrollHeight
  }

  function fail(text, again) {
    els.error.textContent = ""
    els.error.hidden = !text
    if (!text) return
    els.error.appendChild(el("span", { text: text + " " }))
    if (again) els.error.appendChild(el("button", { type: "button", text: "Try again", onclick: again }))
  }

  // ── Chatting ───────────────────────────────────────────────────────────────

  function merge(rows) {
    var known = {}
    messages.forEach(function (m) { known[m.id] = true })
    var fresh = rows.filter(function (m) { return !known[m.id] })
    if (fresh.length) messages = messages.concat(fresh)
    return fresh
  }

  function nextId() {
    return Date.now().toString(36) + Math.random().toString(36).slice(2, 10)
  }

  /** Shows the message at once, then replaces it with the saved one. */
  function deliver(body, text, file) {
    var id = nextId()
    var temp = { id: "tmp-" + id, from: "visitor", type: "text", text: text, waiting: true, created_at: new Date().toISOString() }
    messages.push(temp)
    draw()
    els.log.scrollTop = els.log.scrollHeight
    function attempt() {
      fail(null)
      if (preview) {
        temp.waiting = false
        return draw()
      }
      withSession(function () {
        if (!file) return call("POST", "/messages", Object.assign({ client_message_id: id, page_url: location.href }, body))
        var form = new FormData()
        form.append("file", file)
        form.append("client_message_id", id)
        return call("POST", "/uploads", form)
      }).then(
        function (saved) {
          state.sent = true
          save()
          var at = messages.indexOf(temp)
          var have = messages.some(function (m) { return m.id === saved.id })
          if (at >= 0) have ? messages.splice(at, 1) : messages.splice(at, 1, saved)
          draw()
          poll(true)
        },
        function (e) {
          var final = e.status === 403 || e.status === 422
          if (final) messages.splice(messages.indexOf(temp), 1)
          draw()
          fail(e.status ? e.message : "Not sent. Check your connection.", final ? null : attempt)
        },
      )
    }
    attempt()
  }

  function sendText() {
    var text = els.input.value.trim()
    if (!text) return
    els.input.value = ""
    els.input.style.height = "auto"
    deliver({ text: text }, text)
  }

  function sendFile() {
    var f = els.file.files[0]
    els.file.value = ""
    if (!f) return
    if (f.size > 10 * 1024 * 1024) return fail("Files can be at most 10 MB.")
    deliver(null, f.name, f)
  }

  function unread() {
    var seen = -1
    messages.forEach(function (m, i) { if (m.id === state.seen) seen = i })
    return messages.slice(seen + 1).filter(function (m) { return m.from === "team" }).length
  }

  function markSeen() {
    var last = messages.filter(function (m) { return !m.waiting }).pop()
    if (last && state.seen !== last.id) {
      state.seen = last.id
      save()
    }
    showBadge()
  }

  function showBadge() {
    var n = open ? 0 : unread()
    els.badge.hidden = !n
    els.badge.textContent = n > 9 ? "9+" : String(n)
    els.launch.setAttribute("aria-label", (config.button_text || "Open chat") + (n ? ", " + n + " new" : ""))
  }

  function poll(now) {
    clearTimeout(timer)
    if (preview) return
    // Quiet until this visitor has written; quicker while the chat is open.
    var wait = now ? 1200 : open ? 4000 : 20000
    timer = setTimeout(function () {
      if (!state.token || !state.sent || document.hidden) return poll()
      refresh().then(function () { poll() }, function (e) {
        if (e.status === 401) {
          state = { token: null, seen: null, sent: false }
          save()
        }
        poll()
      })
    }, wait)
  }

  function refresh() {
    var last = messages.filter(function (m) { return !m.waiting }).pop()
    return call("GET", "/messages?seen=" + (open ? 1 : 0) + (last ? "&after=" + last.id : "")).then(function (d) {
      profile = d.profile
      blocked = d.blocked
      var fresh = merge(d.messages)
      if (open && fresh.length) {
        showBody()
        markSeen()
      }
      showBadge()
    })
  }

  function toggle() {
    open = !open
    applyOpen()
    if (open) {
      var first = els.ask.hidden ? els.input : els.ask.querySelector("input")
      if (first && !preview) first.focus()
      if (state.sent) poll(true)
    } else {
      showBadge()
      if (!preview) els.launch.focus()
    }
  }

  // ── Start ──────────────────────────────────────────────────────────────────

  function start(c) {
    config = c
    build()
    if (state.token && state.sent) refresh().then(function () { poll() }, function () { poll() })
    else poll()
  }

  function ready(fn) {
    document.body ? fn() : document.addEventListener("DOMContentLoaded", fn)
  }

  if (preview) {
    // The set-up screen shows the real widget with settings that aren't saved yet.
    window.addEventListener("message", function (e) {
      if (e.source !== window.parent || !e.data || e.data.type !== "omni-widget-preview") return
      ready(function () {
        config = e.data.config
        open = !!e.data.open
        messages = []
        state.asked = !e.data.form
        build()
      })
    })
    window.parent.postMessage({ type: "omni-widget-ready" }, "*")
    return
  }
  call("GET", "/config").then(function (c) { ready(function () { start(c) }) }, function () {
    /* Switched off or not allowed on this website: show nothing. */
  })
})()
