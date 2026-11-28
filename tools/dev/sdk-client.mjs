// Real MCP client test with the official TypeScript SDK (Streamable HTTP + Bearer).
//   OJS_MCP_URL=... OJS_MCP_TOKEN=... node tools/dev/sdk-client.mjs
// Run it from a folder where @modelcontextprotocol/sdk is installed (npm i @modelcontextprotocol/sdk).
import { Client } from '@modelcontextprotocol/sdk/client/index.js';
import { StreamableHTTPClientTransport } from '@modelcontextprotocol/sdk/client/streamableHttp.js';

const url = new URL(process.env.OJS_MCP_URL ?? 'http://localhost:8090/index.php/index/api/v1/mcp');
const transport = new StreamableHTTPClientTransport(url, {
  requestInit: { headers: { Authorization: `Bearer ${process.env.OJS_MCP_TOKEN}` } },
});
const client = new Client({ name: 'ojsbr-mcp-sdk-test', version: '1.0.0' });
await client.connect(transport);
console.log('server:', client.getServerVersion());
const { tools } = await client.listTools();
console.log('tools:', tools.length, tools.map((t) => t.name).join(', '));
const journals = await client.callTool({ name: 'list_journals', arguments: {} });
console.log('list_journals:', journals.structuredContent.journals.map((j) => `${j.path} (${j.roles.join('/')})`).join('; '));
const list = await client.callTool({ name: 'list_submissions', arguments: { journal: 'jornala', count: 5 } });
console.log('list_submissions:', list.structuredContent.itemsMax, 'items;', list.structuredContent.items.map((s) => `#${s.submissionId} ${s.stage}/${s.status}`).join(', '));
const denied = await client.callTool({ name: 'get_submission', arguments: { journal: 'jornala', submissionId: 3 } });
console.log('get_submission of journal B through A -> isError:', denied.isError, denied.structuredContent.error);
await client.close();
