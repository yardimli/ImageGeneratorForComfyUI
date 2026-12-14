"""Run a checked or reviewed program as the worker OS user. This is not a sandbox."""
import base64
import os
from pathlib import Path
import signal
import subprocess
import sys
import tempfile
import threading


def linux_limits():
    import resource
    resource.setrlimit(resource.RLIMIT_AS, (768 << 20, 768 << 20))
    resource.setrlimit(resource.RLIMIT_FSIZE, (16 << 20, 16 << 20))
    resource.setrlimit(resource.RLIMIT_CORE, (0, 0))


def terminate(child):
    if os.name == "nt":
        try:
            subprocess.run([os.path.join(os.environ["SystemRoot"], "System32", "taskkill.exe"),
                            "/PID", str(child.pid), "/T", "/F"], timeout=4,
                           stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        except (OSError, subprocess.TimeoutExpired):
            pass
    else:
        try:
            os.killpg(child.pid, signal.SIGKILL)
        except ProcessLookupError:
            pass
    if child.poll() is None:
        child.kill()


def execute(job):
    with tempfile.TemporaryDirectory(prefix="dc-vector-") as work:
        root = Path(work)
        (root / "art.py").write_bytes(job["code"].encode("utf-8"))
        checking = job.get("check_stdout") is True
        for i, data in enumerate([] if checking else job["references"], 1):
            (root / f"ref{i}.jpg").write_bytes(base64.b64decode(data, validate=True))

        env = {k: os.environ[k] for k in ("SystemRoot", "WINDIR", "SYSTEMROOT")
               if k in os.environ}
        env.update(HOME=work, TEMP=work, TMP=work, TMPDIR=work, OPENBLAS_NUM_THREADS="1",
                   OMP_NUM_THREADS="1", MKL_NUM_THREADS="1")
        cmd = [sys.executable, "-I", "-B", "-X", "utf8", "art.py"]
        if checking:
            cmd = [sys.executable, "-I", "-B", "-S", "-X", "utf8", str(Path(__file__).with_name("stdout_check.py"))]
        with subprocess.Popen(cmd, cwd=work, env=env, stdin=subprocess.DEVNULL,
                              stdout=subprocess.PIPE, stderr=subprocess.PIPE,
                              start_new_session=os.name != "nt",
                              preexec_fn=linux_limits if sys.platform == "linux" else None) as child:
            output, errors = bytearray(), bytearray()
            overflow = threading.Event()

            def collect(stream, dest, limit):
                while chunk := stream.read1(16384):
                    if len(dest) + len(chunk) > limit:
                        overflow.set()
                        return
                    dest.extend(chunk)

            readers = [threading.Thread(target=collect, args=args, daemon=True) for args in
                       [(child.stdout, output, 3 * 1024 * 1024), (child.stderr, errors, 65536)]]
            for thread in readers:
                thread.start()
            try:
                import time
                deadline = time.monotonic() + 20
                while child.poll() is None:
                    if overflow.wait(0.05) or time.monotonic() >= deadline:
                        terminate(child)
                        child.wait()
                        break
                for thread in readers:
                    thread.join(timeout=1)
                if overflow.is_set():
                    raise ValueError("Script output exceeds 3 MiB SVG or 64 KiB diagnostics")
                if time.monotonic() >= deadline or any(t.is_alive() for t in readers):
                    raise ValueError("Python exceeded the 20 second time limit")
                if checking and child.returncode == 42:
                    return None
                if child.returncode:
                    message = errors.decode("utf-8", "replace").replace(work, ".")
                    raise ValueError(message.strip()[-450:] or "Python execution failed")
                return output.decode("utf-8")
            finally:
                if child.poll() is None or os.name != "nt":
                    terminate(child)
