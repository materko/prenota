#!/usr/bin/env python3
# - Lokálny zachytávač SMTP pre testy samostatnej app (dev/app/setup.sh); nič neodosiela ďalej.
# - Spustenie: python3 smtp-sink.py <priečinok> [port]; počúva len na 127.0.0.1 (predvolený port 2525).
# - Každá správa je súbor <čas>-<poradie>.eml s hlavičkami X-Sink-From, X-Sink-Rcpt a X-Sink-Auth na začiatku.
# - AUTH PLAIN a AUTH LOGIN prijme každé heslo; zapíše len meno používateľa, heslo nikde.
# - STARTTLS odmietne kódom 454 (test šifrovania je v unit testoch jadra s falošným kanálom).
import base64
import itertools
import os
import socketserver
import sys
import time

DIR = sys.argv[1] if len(sys.argv) > 1 else '/tmp/mail'
PORT = int(sys.argv[2]) if len(sys.argv) > 2 else 2525
COUNTER = itertools.count()


class Handler(socketserver.StreamRequestHandler):
    def reply(self, *lines):
        for i, line in enumerate(lines):
            sep = ' ' if i == len(lines) - 1 else '-'
            self.wfile.write((line[:3] + sep + line[4:] + '\r\n').encode())
        self.wfile.flush()

    def read(self):
        raw = self.rfile.readline(1 << 20)
        return None if not raw else raw.decode('utf-8', 'replace').rstrip('\r\n')

    def user_plain(self, token):
        parts = base64.b64decode(token or '').split(b'\0')
        return parts[1].decode('utf-8', 'replace') if len(parts) == 3 else ''

    def handle(self):
        self.reply('220 sink ESMTP')
        sender, rcpt, user = '', [], ''
        while True:
            line = self.read()
            if line is None:
                return
            up = line.upper()
            if up.startswith('EHLO'):
                self.reply('250 sink', '250 AUTH PLAIN LOGIN', '250 8BITMIME', '250 SIZE 26214400')
            elif up.startswith('HELO'):
                self.reply('250 sink')
            elif up.startswith('AUTH PLAIN'):
                token = line[11:].strip()
                if not token:
                    self.reply('334 ')
                    token = self.read() or ''
                user = self.user_plain(token)
                self.reply('235 2.7.0 Authentication successful')
            elif up.startswith('AUTH LOGIN'):
                self.reply('334 VXNlcm5hbWU6')
                user = base64.b64decode(self.read() or '').decode('utf-8', 'replace')
                self.reply('334 UGFzc3dvcmQ6')
                self.read()
                self.reply('235 2.7.0 Authentication successful')
            elif up.startswith('MAIL FROM:'):
                sender, rcpt = line[10:].strip(), []
                self.reply('250 2.1.0 Ok')
            elif up.startswith('RCPT TO:'):
                rcpt.append(line[8:].strip())
                self.reply('250 2.1.5 Ok')
            elif up == 'DATA':
                if not rcpt:
                    self.reply('503 5.5.1 No recipients')
                    continue
                self.reply('354 End data with <CR><LF>.<CR><LF>')
                body = []
                while True:
                    data = self.read()
                    if data is None or data == '.':
                        break
                    body.append(data[1:] if data.startswith('.') else data)
                self.save(sender, rcpt, user, body)
                sender, rcpt = '', []
                self.reply('250 2.0.0 Ok: queued')
            elif up == 'RSET':
                sender, rcpt = '', []
                self.reply('250 2.0.0 Ok')
            elif up == 'NOOP':
                self.reply('250 2.0.0 Ok')
            elif up == 'STARTTLS':
                self.reply('454 4.7.0 TLS not available')
            elif up == 'QUIT':
                self.reply('221 2.0.0 Bye')
                return
            else:
                self.reply('502 5.5.2 Command not recognized')

    def save(self, sender, rcpt, user, body):
        os.makedirs(DIR, exist_ok=True)
        name = '%d-%06d' % (time.time_ns(), next(COUNTER))
        head = ['X-Sink-From: ' + sender, 'X-Sink-Rcpt: ' + ', '.join(rcpt), 'X-Sink-Auth: ' + user]
        tmp = os.path.join(DIR, name + '.tmp')
        with open(tmp, 'w', encoding='utf-8', newline='') as f:
            f.write('\r\n'.join(head + body) + '\r\n')
        os.replace(tmp, os.path.join(DIR, name + '.eml'))


class Server(socketserver.ThreadingTCPServer):
    allow_reuse_address = True
    daemon_threads = True


if __name__ == '__main__':
    with Server(('127.0.0.1', PORT), Handler) as srv:
        srv.serve_forever()
