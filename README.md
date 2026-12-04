# Tornado Engine Broker

A [Tornado Engine](https://github.com/DylanBanta-WM/TornadoEngineCore) core module: everyone in the district's directories reaches Claude only as a pseudonym.

- People appear to Claude as `p-<10 hex>@<role>` (for example `p-1a2b3c4d5e@student`, or `@person` for someone with no role), with names as `[name p-…]` and other identifying values as `[id p-…]`. Phone numbers become `[phone v-…]`. The Broker tab in Administration shows how many people have pseudonyms and loads the directory the first time.
- Names and emails come from Access. Modules add more of what identifies people: GAM (Google), Access-Microsoft-AD and Access-Microsoft-Entra.
- Claude gets MCP tools in the harness: `gam` (when GAM is installed) runs any GAM command, swapping pseudonyms for real addresses before it runs; `broker_info` says whether the broker is ready.
- Website pages Claude opens through the harness (broker view) are filtered the same way.
