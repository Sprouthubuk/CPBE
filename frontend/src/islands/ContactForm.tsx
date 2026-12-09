import { useState, type FormEvent } from "react";
import { api, ApiFailure, errorText } from "../lib/api";

export default function ContactForm({ name, email }: { name: string; email: string }) {
  const [f, setF] = useState({ name, email, kind: "contact" as "contact" | "complaint", topic: "A competition", orderNumber: "", message: "", website: "" });
  const [state, setState] = useState<"idle" | "busy" | "sent">("idle");
  const [reference, setReference] = useState<string | null>(null);
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [error, setError] = useState<string | null>(null);
  async function submit(e: FormEvent) {
    e.preventDefault();
    setState("busy"); setErrors({}); setError(null);
    try {
      const r = await api<{ reference: string | null }>("/api/contact", { json: { ...f, orderNumber: f.orderNumber.trim() || null } });
      setReference(r?.reference ?? null);
      setState("sent");
    } catch (err) {
      const errs: Record<string, string> = {};
      if (err instanceof ApiFailure && err.body?.errors) for (const [k, v] of Object.entries(err.body.errors)) errs[k] = v[0];
      setErrors(errs);
      setError(Object.keys(errs).length ? null : errorText(err));
      setState("idle");
    }
  }
  // SOW 2.21: the reference number, also in the confirmation email.
  if (state === "sent") return (
    <div className="card card-hot card-p stack g12" role="status" data-testid="contact-sent">
      <h2 className="h3">{f.kind === "complaint" ? "Complaint Received" : "Message Sent"}</h2>
      {reference && <p className="p" style={{ textAlign: "left", margin: 0 }}>Your reference is <strong data-wg-notranslate translate="no">{reference}</strong>.</p>}
      <p className="p" style={{ textAlign: "left", margin: 0 }}>We’ve emailed you a confirmation and we’ll reply by email.{f.kind === "complaint" ? <> See how we handle complaints in our <a href="/legal/complaints">complaints policy</a>.</> : null}</p>
    </div>
  );
  return (
    <form className="card card-hot card-p stack g12" onSubmit={submit} data-testid="contact-form">
      <h2 className="h3">Send A Message</h2>
      <div className="field"><label htmlFor="nm">Name</label><input className="inp" id="nm" autoComplete="name" value={f.name} onChange={(e) => setF({ ...f, name: e.target.value })} required />{errors.name && <span className="err">{errors.name}</span>}</div>
      <div className="field"><label htmlFor="em">Email</label><input className="inp" id="em" type="email" autoComplete="email" value={f.email} onChange={(e) => setF({ ...f, email: e.target.value })} required />{errors.email && <span className="err">{errors.email}</span>}</div>
      <fieldset className="field" style={{ border: 0, padding: 0, margin: 0 }}>
        <legend style={{ fontWeight: 800, marginBottom: 6 }}>Is this a question or a complaint?</legend>
        <div className="row g12 wrapx">
          {([["contact", "A question or request"], ["complaint", "A complaint"]] as const).map(([v, label]) => (
            <label key={v} className="row g8 tap" style={{ alignItems: "center", fontWeight: 700 }}><input type="radio" name="kind" value={v} checked={f.kind === v} onChange={() => setF({ ...f, kind: v })} style={{ width: 20, height: 20 }} />{label}</label>
          ))}
        </div>
      </fieldset>
      <div className="field"><label htmlFor="tp">What’s it about?</label><select className="inp" id="tp" value={f.topic} onChange={(e) => setF({ ...f, topic: e.target.value })}>{["A competition", "My wallet or a payment", "A win or prize", "My account", "Something else"].map((t) => <option key={t}>{t}</option>)}</select></div>
      <div className="field"><label htmlFor="on">Order number (if it’s about an order)</label><input className="inp" id="on" value={f.orderNumber} maxLength={40} onChange={(e) => setF({ ...f, orderNumber: e.target.value })} placeholder="e.g. CP-3A9F2B7C" />{errors.orderNumber && <span className="err">{errors.orderNumber}</span>}</div>
      <div className="field"><label htmlFor="ms">{f.kind === "complaint" ? "What happened?" : "Message"}</label><textarea className="inp" id="ms" value={f.message} maxLength={3000} onChange={(e) => setF({ ...f, message: e.target.value })} required />{errors.message && <span className="err">{errors.message}</span>}</div>
      <input type="text" name="website" tabIndex={-1} autoComplete="off" value={f.website} onChange={(e) => setF({ ...f, website: e.target.value })} className="sr-only" aria-hidden="true" />
      {error && <div className="notice notice-p" role="alert"><span>{error}</span></div>}
      <button type="submit" className="btn btn-y btn-lg cp-cta" disabled={state === "busy"}>{state === "busy" ? <span className="spin" /> : "Send Message"}</button>
      <p className="hint" style={{ margin: 0, textAlign: "center" }}>We use what you send only to deal with your message. See our <a href="/legal/privacy">Privacy policy</a>.</p>
    </form>
  );
}
