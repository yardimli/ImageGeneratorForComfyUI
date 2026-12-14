"""Check the full syntax tree before running a stdout-only drawing in this child."""
import ast
import builtins
import colorsys
import html
import math
import random
import sys
from collections import Counter
from types import SimpleNamespace
from xml.sax.saxutils import escape, quoteattr

REVIEW = 42
BUILTINS = {name: getattr(builtins, name) for name in (
    "abs all any bool chr dict divmod enumerate filter float format int len list map "
    "max min ord pow print range reversed round set sorted str sum tuple zip"
).split()}
RANDOM = set("seed random uniform randint randrange choice choices sample shuffle gauss triangular getrandbits".split())
METHODS = set(("append extend insert pop remove clear reverse sort index count copy "
               "join replace split rsplit strip lstrip rstrip lower upper startswith endswith "
               "zfill splitlines get items keys values update setdefault add discard").split()) | RANDOM
MODULES = {
    "math": {k: v for k, v in vars(math).items() if not k.startswith("_")},
    "colorsys": {k: v for k, v in vars(colorsys).items() if k.endswith(("_rgb", "_hsv", "_hls", "_yiq"))},
    "random": {k: getattr(random, k) for k in RANDOM | {"Random"}},
    "html": {"escape": html.escape},
    "xml.sax.saxutils": {"quoteattr": quoteattr, "escape": escape},
    "sys": {"stdout": SimpleNamespace(write=sys.stdout.write)},
}
NODES = (
    ast.Module, ast.Expr, ast.Assign, ast.AugAssign, ast.FunctionDef, ast.arguments,
    ast.arg, ast.Return, ast.If, ast.IfExp, ast.For, ast.While, ast.Break, ast.Continue,
    ast.Pass, ast.Call, ast.keyword, ast.Name, ast.Load, ast.Store, ast.Attribute,
    ast.Tuple, ast.List, ast.Dict, ast.Set, ast.Slice, ast.Subscript, ast.Starred,
    ast.ListComp, ast.DictComp, ast.SetComp, ast.GeneratorExp, ast.comprehension,
    ast.Constant, ast.JoinedStr, ast.FormattedValue, ast.Compare, ast.cmpop,
    ast.BinOp, ast.operator, ast.UnaryOp, ast.unaryop, ast.BoolOp, ast.boolop,
)


def method_aliases(nodes, modules, scope, functions):
    # A bare call can use a directly bound, approved method. Keep the binding
    # intact (the receiver can later change). Don't infer ambiguous aliases.
    stores = Counter(n.id for n in nodes if isinstance(n, ast.Name) and isinstance(n.ctx, ast.Store))
    reserved = set(BUILTINS) | set(scope) | functions | {n.arg for n in nodes if isinstance(n, ast.arg)}
    aliases = set()
    for stmt in nodes:
        if not isinstance(stmt, ast.Assign) or len(stmt.targets) != 1:
            continue
        target, value = stmt.targets[0], stmt.value
        if not isinstance(target, ast.Name) or not isinstance(value, ast.Attribute):
            continue
        if target.id in reserved or stores[target.id] != 1:
            continue
        # The normal tree walk still validates every attribute and its receiver.
        if value.attr in METHODS or (isinstance(value.value, ast.Name) and
                                     callable(modules.get(value.value.id, {}).get(value.attr))):
            aliases.add(target.id)
    return aliases


def prepare(source):
    # Bind only the selected exports. No import machinery is available to art.py.
    tree = ast.parse(source, filename="art.py")
    scope = {}
    modules = {}
    body = []
    for stmt in tree.body:
        if isinstance(stmt, ast.Import):
            for alias in stmt.names:
                if alias.name not in MODULES or "." in alias.name:
                    return None
                key = alias.asname or alias.name
                modules[key] = MODULES[alias.name]
                scope[key] = SimpleNamespace(**modules[key])
        elif isinstance(stmt, ast.ImportFrom):
            if stmt.level or stmt.module not in MODULES:
                return None
            for alias in stmt.names:
                if alias.name not in MODULES[stmt.module]:
                    return None
                scope[alias.asname or alias.name] = MODULES[stmt.module][alias.name]
        else:
            body.append(stmt)
    tree.body = body
    nodes = list(ast.walk(tree))
    functions = {n.name for n in nodes if isinstance(n, ast.FunctionDef)}
    names = set(BUILTINS) | set(scope) | functions | {"__name__"}
    names.update(n.id for n in nodes if isinstance(n, ast.Name) and isinstance(n.ctx, ast.Store))
    names.update(n.arg for n in nodes if isinstance(n, ast.arg))
    calls = set(BUILTINS) | functions | {k for k, v in scope.items() if callable(v)}
    calls.update(method_aliases(nodes, modules, scope, functions))
    output = False
    for n in nodes:
        if not isinstance(n, NODES):
            return None
        if isinstance(n, ast.FunctionDef) and (n.decorator_list or n.name.startswith("__")):
            return None
        if isinstance(n, ast.Name) and (n.id not in names or (n.id.startswith("__") and n.id != "__name__")):
            return None
        if isinstance(n, ast.Attribute):
            if not isinstance(n.ctx, ast.Load):
                return None
            if isinstance(n.value, ast.Name) and n.attr in modules.get(n.value.id, {}):
                continue
            if n.attr == "write" and isinstance(n.value, ast.Attribute) and n.value.attr == "stdout":
                continue
            if n.attr not in METHODS:
                return None
        if isinstance(n, ast.Call):
            if isinstance(n.func, ast.Name):
                if n.func.id not in calls:
                    return None
                if n.func.id == "print":
                    if any(k.arg not in ("end", "sep", "flush") for k in n.keywords):
                        return None
                    output = True
            elif isinstance(n.func, ast.Attribute):
                if n.func.attr == "write":
                    output = True
            else:
                return None
    if not output:
        return None
    scope.update(__builtins__=BUILTINS, __name__="__main__")
    return compile(tree, "art.py", "exec", dont_inherit=True), scope


def deny_io(event, args):
    if event in ("open", "import", "compile", "builtins.input") or event.startswith(
        ("os.", "shutil.", "subprocess.", "socket.", "ctypes.", "winreg.", "urllib.")
    ):
        raise PermissionError("External operations require review")


if __name__ == "__main__":
    try:
        with open("art.py", "rb") as stream:
            prepared = prepare(stream.read().decode("utf-8"))
    except Exception:
        prepared = None
    if prepared is None:
        sys.exit(REVIEW)
    code, namespace = prepared
    sys.addaudithook(deny_io)
    try:
        exec(code, namespace)
    except PermissionError:
        sys.exit(REVIEW)
    except Exception as error:
        # The audit hook blocks traceback's source-file reads. Only report art.py frames.
        trace = error.__traceback__
        frames = []
        while trace:
            frame = trace.tb_frame.f_code
            if frame.co_filename == "art.py":
                frames.append(f"art.py line {trace.tb_lineno} in {frame.co_name}")
            trace = trace.tb_next
        for entry in frames[-6:]:
            print(entry, file=sys.stderr)
        print(f"{type(error).__name__}: {error}", file=sys.stderr)
        sys.exit(1)
