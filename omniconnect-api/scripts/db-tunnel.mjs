// Opens an SSH tunnel from the dev PC to the remote MySQL server.
// Reads connection settings from ../secret/.env (OmniConnect/secret/.env) — never hard-code them.
//   npm run db:tunnel   → listens on 127.0.0.1:DB_TUNNEL_PORT and forwards to DB_REMOTE_HOST:DB_REMOTE_PORT over SSH.
import { readFileSync } from 'node:fs';
import net from 'node:net';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { Client } from 'ssh2';

const here = path.dirname(fileURLToPath(import.meta.url));
const envPath = process.env.OMNI_SECRET_ENV ?? path.resolve(here, '../../secret/.env');

const env = Object.fromEntries(
  readFileSync(envPath, 'utf8')
    .split(/\r?\n/)
    .filter((l) => l.trim() && !l.trim().startsWith('#') && l.includes('='))
    .map((l) => {
      const i = l.indexOf('=');
      return [l.slice(0, i).trim(), l.slice(i + 1).trim().replace(/^"(.*)"$/, '$1')];
    }),
);

const required = ['SSH_HOST', 'SSH_USER', 'SSH_PASSWORD', 'DB_TUNNEL_PORT', 'DB_REMOTE_HOST', 'DB_REMOTE_PORT'];
const missing = required.filter((k) => !env[k]);
if (missing.length) {
  console.error(`Missing in ${envPath}: ${missing.join(', ')}`);
  process.exit(1);
}

const localPort = Number(env.DB_TUNNEL_PORT);
const ssh = new Client();

ssh
  .on('ready', () => {
    const server = net.createServer((socket) => {
      ssh.forwardOut('127.0.0.1', socket.remotePort ?? 0, env.DB_REMOTE_HOST, Number(env.DB_REMOTE_PORT), (err, stream) => {
        if (err) {
          console.error('forward error:', err.message);
          socket.destroy();
          return;
        }
        socket.pipe(stream).pipe(socket);
        stream.on('error', () => socket.destroy());
        socket.on('error', () => stream.destroy());
      });
    });
    server.listen(localPort, '127.0.0.1', () =>
      console.log(`DB tunnel ready: 127.0.0.1:${localPort} → ${env.SSH_HOST} → ${env.DB_REMOTE_HOST}:${env.DB_REMOTE_PORT}`),
    );
  })
  .on('error', (err) => {
    console.error('SSH error:', err.message);
    process.exit(1);
  })
  .on('close', () => {
    console.error('SSH connection closed.');
    process.exit(1);
  })
  .connect({
    host: env.SSH_HOST,
    port: Number(env.SSH_PORT || 22),
    username: env.SSH_USER,
    password: env.SSH_PASSWORD,
    keepaliveInterval: 15000,
  });
