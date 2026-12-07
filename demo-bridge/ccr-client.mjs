// Signs in to the ccr-d11 MCP (client credentials) and sends it JSON-RPC.
// Used by ccr.mjs to pass Claude's calls through, and by site.mjs to check a
// page against the CCR before it is published.

export class CcrClient {
  constructor({ url, clientId, clientSecret } = {}) {
    this.url = (url || process.env.CCR_URL || 'http://ccr-d11.ddev.site').replace(/\/$/, '');
    this.clientId = clientId || process.env.CCR_CLIENT_ID || 'rendering-service';
    this.clientSecret = clientSecret ?? process.env.CCR_CLIENT_SECRET ?? '';
    this.token = null;
    this.tokenExpires = 0;
    this.nextId = 1;
  }

  async getToken(force = false) {
    if (!force && this.token && Date.now() < this.tokenExpires) {
      return this.token;
    }
    if (!this.clientSecret) {
      throw new Error('CCR_CLIENT_SECRET is not set.');
    }
    const response = await fetch(`${this.url}/oauth/token`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
      body: new URLSearchParams({ grant_type: 'client_credentials', client_id: this.clientId, client_secret: this.clientSecret }),
    });
    if (!response.ok) {
      throw new Error(`The CCR refused the sign-in (HTTP ${response.status}). Check CCR_CLIENT_SECRET and that ccr-d11 is running.`);
    }
    const body = await response.json();
    this.token = body.access_token;
    // Renew a minute early.
    this.tokenExpires = Date.now() + (Number(body.expires_in || 3600) - 60) * 1000;
    return this.token;
  }

  /** One JSON-RPC call to POST /mcp/post. Returns the result, nulls dropped. */
  async rpc(method, params) {
    for (let attempt = 0; attempt < 2; attempt++) {
      const bearer = await this.getToken(attempt > 0);
      const response = await fetch(`${this.url}/mcp/post`, {
        method: 'POST',
        headers: {
          Authorization: `Bearer ${bearer}`,
          'Content-Type': 'application/json',
          Accept: 'application/json, text/event-stream',
        },
        body: JSON.stringify({ jsonrpc: '2.0', id: this.nextId++, method, params: params ?? {} }),
      });
      if (response.status === 401 && attempt === 0) {
        continue;
      }
      if (!response.ok) {
        throw new Error(`The CCR answered HTTP ${response.status} to ${method}.`);
      }
      const body = await readBody(response);
      if (body.error) {
        throw new Error(body.error.message || `The CCR returned an error to ${method}.`);
      }
      return withoutNulls(body.result);
    }
    throw new Error('The CCR refused the token twice.');
  }

  /** Calls one CCR tool and returns its JSON answer. Throws on an error answer. */
  async tool(name, args) {
    const result = await this.rpc('tools/call', { name, arguments: args });
    const value = JSON.parse(result.content[0].text);
    if (result.isError || value.status === 'error') {
      throw new Error(`${name}: ${value.message || value.error || 'the CCR returned an error'}`);
    }
    return value;
  }
}

// The CCR answers in JSON; accept an event stream too.
async function readBody(response) {
  const text = await response.text();
  if ((response.headers.get('content-type') || '').includes('text/event-stream')) {
    const data = text.split('\n').filter((line) => line.startsWith('data:')).map((line) => line.slice(5).trim());
    return JSON.parse(data[data.length - 1]);
  }
  return JSON.parse(text);
}

// Drops null properties: the CCR sends "text": null on listed resources,
// which a strict client rejects.
function withoutNulls(value) {
  if (Array.isArray(value)) {
    return value.map(withoutNulls);
  }
  if (value && typeof value === 'object') {
    return Object.fromEntries(Object.entries(value).filter(([, v]) => v !== null).map(([k, v]) => [k, withoutNulls(v)]));
  }
  return value;
}
