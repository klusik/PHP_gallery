# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/qt_installer_update_feed.py
# Module Type: Windows qualification fixture
# Purpose: Deliver exact test installer metadata through the normal WinApp transport.
# Responsibilities: Serve a closed, loopback-only update origin with ephemeral trust.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)

"""Fixture feed for an isolated installed app, without changes to its updater."""

import hashlib
import json
import os
from pathlib import Path
import re
import shutil
import socket
import socketserver
import ssl
import subprocess
import sys
import threading
from typing import BinaryIO

from uploader.self_update import API_URL

# Purpose: Bound admission of one HTTP CONNECT and HTTPS request.
# Type: int. Units: header bytes. Scope: one request in the closed fixture feed.
# Consumers: _read_request. Rationale: No forwarded or arbitrary-size messages.
REQUEST_LIMIT = 8192
# Purpose: Bound local TLS and certificate setup independently of app deadlines.
# Type: int. Units: seconds. Scope: one fixture connection or OpenSSL invocation.
# Consumers: FixtureRequest.handle, InstallerUpdateFeed.__init__.
# Rationale: Enough for localhost I/O on the hosted Windows desktop.
FIXTURE_IO_SECONDS = 30

CONNECT_ORIGINS = (b'api.github.com:443', b'github.com:443')
RELEASE_PAGE = API_URL.removeprefix('https://api.github.com') + '?per_page=100&page=1'
FIXTURE_RELEASE_PREFIX = '/klusik/PHP_gallery/releases/download/v_0.0.0/'


def _read_request(reader: BinaryIO) -> list[bytes]:
    """Collect a bounded request line and drain its fixed HTTP header frame.

    Args:
        reader (BinaryIO): Buffered plaintext or TLS socket reader.
    Returns:
        list[bytes]: Exactly three method, target and version fields when valid,
            or an empty list for an incomplete or oversized request.
    """
    line = reader.readline(REQUEST_LIMIT + 1)
    remaining = REQUEST_LIMIT - len(line)
    while remaining > 0:
        header = reader.readline(remaining + 1)
        if header == b'\r\n':
            return line.split()
        if not header:
            break
        remaining -= len(header)
    return []


class FixtureRequest(socketserver.StreamRequestHandler):
    """Serve only one authorized synthetic request through a local TLS tunnel."""

    def handle(self) -> None:
        """Map the API and the candidate installer URL to static fixture data.

        Returns:
            None: One synthetic request completes or the connection is closed.
        """
        self.request.settimeout(FIXTURE_IO_SECONDS)
        fields = _read_request(self.rfile)
        if len(fields) != 3 or fields[0] != b'CONNECT' or fields[1] not in CONNECT_ORIGINS:
            return

        fixture = self.server
        self.wfile.write(b'HTTP/1.1 200 Connection Established\r\n\r\n')
        with fixture.context.wrap_socket(self.request, server_side=True) as tunnel:
            with tunnel.makefile('rb') as reader:
                fields = _read_request(reader)
            if len(fields) != 3 or fields[0] != b'GET':
                return

            route = fields[1].decode('ascii', errors='replace')
            if route == RELEASE_PAGE:
                tunnel.sendall(
                    f'HTTP/1.1 200 OK\r\nContent-Type: application/json\r\n'
                    f'Content-Length: {len(fixture.metadata)}\r\nConnection: close\r\n\r\n'
                    .encode('ascii') + fixture.metadata
                )
                fixture.metadata_requests += 1
            elif route == fixture.installer_route:
                tunnel.sendall(
                    f'HTTP/1.1 200 OK\r\nContent-Type: application/octet-stream\r\n'
                    f'Content-Length: {fixture.installer_size}\r\nConnection: close\r\n\r\n'
                    .encode('ascii')
                )
                with fixture.installer.open('rb') as stream, tunnel.makefile('wb') as output:
                    shutil.copyfileobj(stream, output)
                fixture.installer_requests += 1
            else:
                tunnel.sendall(b'HTTP/1.1 404 Not Found\r\nContent-Length: 0\r\nConnection: close\r\n\r\n')


class InstallerUpdateFeed(socketserver.ThreadingTCPServer):
    """Host a private, file-backed update feed for a disposable launch environment."""

    daemon_threads = True

    def __init__(
        self, installer: Path, version: str, expected_digest: str, work: Path,
    ) -> None:
        """Bind the loopback fixture to verified bytes and a newly made test CA.

        Args:
            installer (Path): Exact candidate installer from the frozen build.
            version (str): Verified candidate version from the build metadata.
            expected_digest (str): SHA-256 from the independent build descriptor.
            work (Path): Private scratch directory created for the certificate.
        Returns:
            None: A local listener and exact installer response are prepared.
        Raises:
            RuntimeError: Artifact identity or the fixture's test TLS is unavailable.
            OSError: A local file or socket cannot be opened.
        """
        self.installer = installer
        self.installer_size = installer.stat().st_size
        with installer.open('rb') as source:
            if hashlib.file_digest(source, 'sha256').hexdigest() != expected_digest:
                raise RuntimeError('Fixture installer disagrees with the verified descriptor.')
        if installer.name != f'PHPGalleryUploader-{version}-Setup.exe':
            raise RuntimeError('Fixture installer filename disagrees with its version.')
        self.installer_route = FIXTURE_RELEASE_PREFIX + installer.name
        self.metadata = json.dumps([{
            'id': 1, 'draft': False, 'prerelease': False,
            'assets': [{
                'id': 1, 'name': installer.name, 'size': self.installer_size,
                'browser_download_url': 'https://github.com' + self.installer_route,
                'digest': f'sha256:{expected_digest}',
            }],
        }]).encode('utf-8')
        self.metadata_requests = 0
        self.installer_requests = 0
        self.first_transport_error: str | None = None

        work.mkdir()
        self.certificate = work / 'fixture-certificate.pem'
        root_key = work / 'fixture-ca-key.pem'
        key = work / 'fixture-server-key.pem'
        request = work / 'fixture-server.csr'
        server_certificate = work / 'fixture-server.pem'
        extensions = work / 'fixture-extensions.cnf'
        extensions.write_text(
            'basicConstraints=critical,CA:FALSE\n'
            'keyUsage=critical,digitalSignature,keyEncipherment\n'
            'extendedKeyUsage=serverAuth\n'
            'subjectKeyIdentifier=hash\n'
            'authorityKeyIdentifier=keyid,issuer\n'
            'subjectAltName=DNS:api.github.com,DNS:github.com\n',
            encoding='ascii',
        )
        openssl = shutil.which('openssl')
        if openssl is None and os.name == 'nt':
            packaged = Path(os.environ['ProgramFiles']) / 'Git' / 'usr' / 'bin' / 'openssl.exe'
            if packaged.is_file():
                openssl = str(packaged)
        if openssl is None:
            raise RuntimeError('OpenSSL is unavailable for disposable update fixture trust.')
        subprocess.run(
            [openssl, 'req', '-new', '-x509', '-newkey', 'rsa:2048', '-nodes',
             '-days', '1', '-subj', '/CN=Disposable WinApp qualification',
             '-addext', 'basicConstraints=critical,CA:TRUE',
             '-addext', 'keyUsage=critical,keyCertSign,cRLSign',
             '-addext', 'subjectKeyIdentifier=hash',
             '-keyout', str(root_key), '-out', str(self.certificate)],
            check=True, capture_output=True, timeout=FIXTURE_IO_SECONDS,
        )
        subprocess.run(
            [openssl, 'req', '-new', '-newkey', 'rsa:2048', '-nodes',
             '-subj', '/CN=api.github.com', '-keyout', str(key), '-out', str(request)],
            check=True, capture_output=True, timeout=FIXTURE_IO_SECONDS,
        )
        subprocess.run(
            [openssl, 'x509', '-req', '-sha256', '-days', '1', '-CAcreateserial',
             '-CA', str(self.certificate), '-CAkey', str(root_key), '-in', str(request),
             '-extfile', str(extensions), '-out', str(server_certificate)],
            check=True, capture_output=True, timeout=FIXTURE_IO_SECONDS,
        )
        self.context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
        self.context.load_cert_chain(server_certificate, key)
        self._thread = None
        super().__init__(('127.0.0.1', 0), FixtureRequest)
        self._thread = threading.Thread(target=self.serve_forever, daemon=True)
        self._thread.start()

    def environment(self, app_environment: dict[str, str]) -> dict[str, str]:
        """Scope temporary certificate trust and the closed feed to the test app.

        Args:
            app_environment (dict[str, str]): Isolated WinApp process environment.
        Returns:
            dict[str, str]: Child-only proxy and trust with inherited proxy variables removed.
        """
        values = {
            key: value for key, value in app_environment.items()
            if key.casefold() not in ('http_proxy', 'https_proxy', 'all_proxy', 'no_proxy')
        }
        port = self.server_address[1]
        values.update({
            'https_proxy': f'http://127.0.0.1:{port}',
            'no_proxy': '127.0.0.1,localhost',
            'SSL_CERT_FILE': str(self.certificate),
        })
        return values

    def handle_error(self, request: socket.socket, client_address: tuple[str, int]) -> None:
        """Keep the first bounded TLS/socket failure for fixture diagnosis.

        Args:
            request (socket.socket): Accepted socket owned by the fixture server.
            client_address (tuple[str, int]): Local peer and its ephemeral port.
        Returns:
            None: Retains only a safe category or an OpenSSL reason token.
        """
        error = sys.exc_info()[1]
        reason = getattr(error, 'reason', '') or type(error).__name__
        if self.first_transport_error is None and re.fullmatch(r'[a-zA-Z0-9_]{1,80}', reason):
            self.first_transport_error = reason

    def server_close(self) -> None:
        """Stop the private listener and its one server thread.

        Returns:
            None: The closed fixture can no longer accept application requests.
        """
        if self._thread is not None:
            self.shutdown()
            self._thread.join()
        super().server_close()
