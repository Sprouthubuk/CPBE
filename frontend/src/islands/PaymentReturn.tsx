import { useEffect, useState } from "react";
import { api, errorText } from "../lib/api";
import { restoreAside } from "../lib/basket";
import type { OrderView } from "../lib/types";

/** /payment/failed and /payment/cancelled: ask the server what Cashflows says, then put the basket back. */
export default function PaymentReturn({ number, leftAs }: { number: string; leftAs: "failed" | "cancelled" }) {
  const [state, setState] = useState<"checking" | "paid" | "closed" | "waiting" | "error">("checking");
  const [msg, setMsg] = useState<string | null>(null);
  const [attempt, setAttempt] = useState(0);
  useEffect(() => {
    if (!number) { setState("closed"); return; }
    api<OrderView>(`/api/orders/${encodeURIComponent(number)}/return`, { json: { leftAs } })
      .then((o) => {
        if (o.status === "paid") {
          window.location.replace(number.startsWith("CM-") ? `/account/membership?paid=${encodeURIComponent(number)}`
            : number.startsWith("CD-") ? `/account/wallet?deposit=${encodeURIComponent(number)}` : `/order/${encodeURIComponent(number)}`);
          setState("paid");
          return;
        }
        // Cashflows hasn't said either way yet: it may still go through, so don't say nothing was taken, and keep
        // the basket aside (putting it back invites paying twice).
        if (o.status === "pending_payment" || o.status === "created") { setState("waiting"); return; }
        restoreAside(number);
        setState("closed");
      })
      // The check itself failed (no connection, the site busy, signed out): we don't know whether the card was charged,
      // so nothing is said about it and the basket stays aside (putting it back invites paying twice).
      .catch((e) => { setMsg(errorText(e)); setState("error"); });
  }, [number, leftAs, attempt]);
  const orderHref = number.startsWith("CD-") ? "/account/wallet" : number.startsWith("CM-") ? "/account/membership" : `/order/${encodeURIComponent(number)}`;
  if (state === "checking" || state === "paid") return <div className="card empty"><span className="spin" /> Checking with the payment provider…</div>;
  if (state === "waiting") return (
    <div className="card card-p stack g12" style={{ alignItems: "center", textAlign: "center" }} data-testid="payment-return">
      <h1 className="h3" style={{ margin: 0 }}>Checking Your Payment</h1>
      <p className="p">We’re still checking with the payment provider whether this payment went through. Please don’t pay again yet: your order page updates by itself, usually within a few minutes.</p>
      <div className="r2" style={{ width: "100%" }}>
        <a className="btn btn-y" href={orderHref}>See The Order</a>
        <a className="btn btn-o" href="/contact">Get Help</a>
      </div>
    </div>
  );
  if (state === "error") return (
    <div className="card card-p stack g12" style={{ alignItems: "center", textAlign: "center" }} data-testid="payment-return">
      <h1 className="h3" style={{ margin: 0 }}>Checking Your Payment</h1>
      <p className="p">We couldn’t check this payment with the payment provider just now. Please don’t pay again yet: see the order, or try the check again in a moment.</p>
      {msg && <p className="hint">{msg}</p>}
      <div className="r2" style={{ width: "100%" }}>
        <button type="button" className="btn btn-y" onClick={() => { setState("checking"); setAttempt((n) => n + 1); }}>Check Again</button>
        <a className="btn btn-o" href={orderHref}>See The Order</a>
      </div>
    </div>
  );
  return (
    <div className="card card-p stack g12" style={{ alignItems: "center", textAlign: "center" }} data-testid="payment-return">
      <h1 className="h3" style={{ margin: 0 }}>{leftAs === "cancelled" ? "Payment Cancelled" : "Payment Didn’t Go Through"}</h1>
      <p className="p">No money was taken by card and no tickets were issued. Anything taken from your wallet for this order has gone back, and your tickets are waiting in your basket.</p>
      <div className="r2" style={{ width: "100%" }}><a className="btn btn-y" href="/basket">Try Again</a><a className="btn btn-o" href="/contact">Get Help</a></div>
    </div>
  );
}
