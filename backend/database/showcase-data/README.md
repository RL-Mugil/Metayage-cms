# Showcase data

One JSON file per client, loaded by `php artisan showcases:import`. Each entry is keyed by any ONE docket number of the invention
(all countries of that invention share the showcase). Figures go in `figures/` (public patent drawings, keep each under ~500 KB).

```json
{
  "entries": [
    {
      "docket": "940M003INCPT",
      "abstract": "...", "applications": "...", "advantages": "...", "uniqueness": "...",
      "claims": "1. A launch vehicle comprising ...",
      "figure": "940M003INCPT.png",
      "source": "https://patents.google.com/patent/..."
    }
  ],
  "gaps": [{ "docket": "...", "reason": "No public text found" }]
}
```

`source` and `gaps` are for humans; the importer ignores them. A showcase whose text staff already edited is never overwritten without `--force`.
