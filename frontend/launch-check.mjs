// The launch check: a launch build (PUBLIC_SEARCH_INDEXING=on) refuses to start while the brand or a company detail is
// still a placeholder anywhere a visitor or an email could show it. Used by astro.config.mjs; tested in tests/unit.
import fs from "node:fs";
import path from "node:path";

const TEXT = /\.(ts|tsx|astro|css|mjs|js|json|html|md|svg|txt|webmanifest|php)$/;

/** Every text file under these folders (relative to `root`, the repository), skipping dependencies and builds. */
function files(root, dirs) {
  const out = [];
  const walk = (dir) => {
    if (!fs.existsSync(dir)) return;
    for (const e of fs.readdirSync(dir, { withFileTypes: true })) {
      if (e.name === "node_modules" || e.name === "dist" || e.name.startsWith(".")) continue;
      const p = path.join(dir, e.name);
      if (e.isDirectory()) walk(p);
      else if (TEXT.test(e.name)) out.push(p);
    }
  };
  for (const d of dirs) walk(path.join(root, d));
  return out;
}

/** Files still holding a placeholder: "Brand Name" anywhere in the site, emails or legal wording; "TBC" in company details. */
export function launchProblems(root) {
  const problems = [];
  for (const f of files(root, ["frontend/src", "frontend/public", "backend/resources/legal", "backend/resources/views"])) {
    const text = fs.readFileSync(f, "utf8");
    if (text.includes("Brand Name")) problems.push(`${path.relative(root, f)}: "Brand Name"`);
  }
  const company = path.join(root, "frontend/src/lib/company.ts");
  if (fs.existsSync(company) && /TBC/.test(fs.readFileSync(company, "utf8"))) problems.push("frontend/src/lib/company.ts: TBC");
  return problems;
}
