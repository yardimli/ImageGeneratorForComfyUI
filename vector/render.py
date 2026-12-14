"""Run checked or approved art.py with the configured interpreter. Only validated geometry reaches the editor and exports."""
import math
import xml.etree.ElementTree as ET
from pathlib import Path
from fontTools.misc.transform import Transform
from fontTools.pens.transformPen import TransformPen
import base64
import json
import re
import sys

import resvg_py
from fontTools.pens.basePen import BasePen
from fontTools.svgLib.path import parse_path

if sys.platform == "linux":
    import resource
    resource.setrlimit(resource.RLIMIT_CPU, (15, 16))
    # Children inherit the CPU limit. Apply a separate memory ceiling to parsing.
    def limit_parser():
        resource.setrlimit(resource.RLIMIT_AS, (768 << 20, 768 << 20))
else:
    def limit_parser():
        pass


# Limit both stored path text and expanded curves used for EPS output.
MAX_PATH_CHARS = 250_000
MAX_SCENE_CHARS = 2_000_000
MAX_PATH_OPS = 20_000
MAX_SCENE_OPS = 120_000


def check(ok, message):
    if not ok:
        raise ValueError(message)


def number(x):
    check(type(x) in (float, int) and -100000 <= x <= 100000, "Coordinate out of range")
    return round(x, 3)


def fmt(x):
    return str(number(x)).removesuffix(".0")


def color(value):
    value={"white":"#ffffff","black":"#000000"}.get(value,value)
    if re.fullmatch(r"#[a-fA-F0-9]{3}",value):
        value="#"+"".join(c*2 for c in value[1:])
    check(re.fullmatch(r"#[0-9a-fA-F]{6}", value), "Use #RRGGBB colors")
    return value


def paint(fill):
    if fill == "none":
        return fill
    if isinstance(fill, list):
        check(len(fill) == 6 and fill[2:4] != fill[:2], "Invalid linear gradient")
        return [number(x) for x in fill[:4]] + [color(x) for x in fill[4:]]
    return color(fill)


class Pen(BasePen):
    def __init__(self, name):
        super().__init__(None)
        self.name = name
        self.ops = []

    def add(self, op, *points):
        if len(self.ops) >= MAX_PATH_OPS:
            raise ValueError(f"Layer {self.name} exceeds {MAX_PATH_OPS:,} drawing operations")
        self.ops.append((op, [number(n) for point in points for n in point]))

    def _moveTo(self, p): self.add("M", p)
    def _lineTo(self, p): self.add("L", p)
    def _curveToOne(self, a, b, c): self.add("C", a, b, c)
    def _closePath(self): self.add("Z")


def layer(name, d, fill, stroke="none", width=1, x=0, y=0, scale=1, groups=None, hidden=False):
    groups = [] if groups is None else groups
    check(isinstance(groups, list) and len(groups) <= 16 and
          all(isinstance(g, str) and re.fullmatch(r"[A-Za-z][A-Za-z0-9_.-]{0,63}", g) for g in groups),
          "Invalid group name or depth (maximum 16)")
    check(type(hidden) is bool, "Invalid layer visibility")
    check(re.fullmatch(r"[A-Za-z][A-Za-z0-9_.-]{0,63}", name), "Invalid layer name")
    check(isinstance(d, str), f"Layer {name} needs a path string")
    check(len(d) <= MAX_PATH_CHARS,
          f"Layer {name} has {len(d):,} path characters (limit {MAX_PATH_CHARS:,})")
    check(len(d) > 2 and re.fullmatch(r"[Mm][0-9 ,.\s+\-EeMmLlHhVvQqTtCcSsAaZz]+", d),
          f"Layer {name} has invalid SVG path syntax")
    check(0 < number(scale) <= 30 and 0 <= number(width) <= 500, "Invalid stroke or scale")
    return dict(name=name, d=d, fill=paint(fill), stroke=color(stroke) if stroke!="none" else stroke,
                width=width, x=number(x), y=number(y), scale=scale, groups=groups, hidden=hidden)



def nums(value):
    return [number(float(n)) for n in re.split(r"[,\s]+",value.strip()) if n]


def transform(value):
    t = Transform()
    while value.strip():
        m = re.match(r"\s*,?\s*(\w+)\(([^()]*)\)",value)
        check(m, "Malformed transform")
        name, args = m[1], nums(m[2])
        if name == "translate":
            t = t.translate(*args)
        elif name == "scale":
            t = t.scale(*args)
        elif name == "rotate":
            x,y = args[1:] or [0,0]
            t = t.translate(x,y).rotate(math.radians(args[0])).translate(-x,-y)
        elif name == "matrix":
            t = t.transform(args)
        else:
            raise ValueError("Unsupported transform")
        value = value[m.end():]
    return t


def geometry(tag,a):
    def get(k, default=0):
        return number(float(a.get(k,default)))
    x,y=get("x"),get("y")
    if tag=="path":
        return a["d"].strip()
    if tag=="rect":
        w,h=get("width"),get("height")
        rx=min(w/2,get("rx",get("ry")))
        ry=min(h/2,get("ry",rx))
        if rx and ry:
            arc=f"A{rx} {ry} 0 0 1 "
            return (f"M{x+rx} {y}H{x+w-rx}{arc}{x+w} {y+ry}V{y+h-ry}{arc}{x+w-rx} {y+h}"
                    f"H{x+rx}{arc}{x} {y+h-ry}V{y+ry}{arc}{x+rx} {y}Z")
        return f"M{x} {y}h{w}v{h}h{-w}Z"
    if tag in ("ellipse","circle"):
        x,y=get("cx"),get("cy")
        rx,ry=get("rx",get("r")),get("ry",get("r"))
        return f"M{x-rx} {y}a{rx} {ry} 0 1 0 {2*rx} 0a{rx} {ry} 0 1 0 {-2*rx} 0Z"
    if tag=="line":
        return f"M{get('x1')} {get('y1')}L{get('x2')} {get('y2')}"
    if tag in ("polygon","polyline"):
        return "M"+" ".join(map(fmt,nums(a["points"])))+("Z" if tag=="polygon" else "")
    raise ValueError("Unsupported SVG element: "+tag)


def read_svg(source):
    check("<!" not in source, "Omit DOCTYPE, comments and entities")
    root=ET.fromstring(source)
    for node in root.iter():
        node.tag=node.tag.removeprefix("{http://www.w3.org/2000/svg}")
        for part in node.attrib.pop("style","").split(";"):
            if part.strip():
                k,v=part.split(":",1)
                node.set(k.strip(),v.strip())
        for k in ("opacity","fill-opacity","stroke-opacity","stop-opacity"):
            check(node.get(k,"1") in ("1","1.0","100%"), "Use opaque colors for EPS")
        check(not set(node.attrib).intersection({"clip-path","mask","filter","stroke-dasharray"})
              and node.get("fill-rule","nonzero")=="nonzero","Use plain nonzero paths without effects")
    check(root.tag=="svg","Print a single SVG")
    a=root.attrib
    bounds=nums(a["viewBox"]) if "viewBox" in a else [0,0,float(a["width"].removesuffix("px")),float(a["height"].removesuffix("px"))]
    x,y,w,h=bounds
    check(x==y==0 and int(w)==w and int(h)==h,"Use viewBox 0 0 width height with integer dimensions")
    gradients={}
    for g in root.iter("linearGradient"):
        check(g.get("gradientUnits")=="userSpaceOnUse" and len(g)==2 and "gradientTransform" not in g.attrib,
              "Use userSpaceOnUse linear gradients with two stops")
        coords=[number(float(g.attrib[k])) for k in ("x1","y1","x2","y2")]
        gradients["url(#"+g.attrib["id"]+")"]=coords+[color(s.attrib["stop-color"]) for s in g]
    layers=[]
    names=set()
    group_ids=set()
    def visit(node,style,t,groups=(),hidden=False):
        if node.tag in ("defs","linearGradient","title","desc"):
            return
        a=node.attrib
        hidden = hidden or a.get("display") == "none"
        t=t.transform(transform(a.get("transform","")))
        style=style|{k:a[k] for k in ("fill","stroke","stroke-width") if k in a}
        if node.tag in ("g","svg"):
            if node.tag == "g":
                check(len(groups)<16, "Maximum 16 nested groups")
                key=re.sub(r"[^A-Za-z0-9_.-]", "-", a.get("id",""))[:64]
                if not key or not key[0].isalpha() or key in group_ids:
                    index=len(group_ids)+1
                    while f"Group-{index}" in group_ids:
                        index+=1
                    key=f"Group-{index}"
                group_ids.add(key)
                groups=(*groups,key)
            for child in node:
                visit(child,style,t,groups,hidden)
            return
        check(len(layers)<1000, "Maximum 1000 shapes")
        d=geometry(node.tag,a)
        name=re.sub(r"[^a-zA-Z0-9_.-]","-",a.get("id",""))[:55]
        if not name or not name[0].isalpha():
            name="layer"+str(len(layers)+1)
        if name in names:
            name=name+"-"+str(len(layers)+1)
        names.add(name)
        fill=style.get("fill","#000000")
        sw=float(style.get("stroke-width","1").removesuffix("px"))
        # Keep arcs compact when the editor can express the transform directly.
        # The original stroke and gradient then share the path's local coordinates.
        if (("a" in d or "A" in d) and t.xy == t.yx == 0 and t.xx == t.yy
                and 0 < t.xx <= 30 and round(t.xx, 3) == t.xx):
            layers.append(layer(name, d, gradients.get(fill, fill), style.get("stroke", "none"),
                                sw, t.dx, t.dy, t.xx, list(groups), hidden))
            return
        if fill in gradients:
            p=gradients[fill]
            fill=[*t.transformPoint(p[:2]),*t.transformPoint(p[2:4]),*p[4:]]
        if t!=Transform():
            pen=Pen(name)
            parse_path(d,TransformPen(pen,t))
            d="".join(op+" ".join(map(fmt,pts)) for op,pts in pen.ops)
            sw*=math.hypot(t.xx,t.xy)
        layers.append(layer(name,d,fill,style.get("stroke","none"),sw,groups=list(groups),hidden=hidden))
    visit(root,{},Transform())
    return dict(width=int(w),height=int(h),layers=layers)


def validate(scene):
    width,height=scene["width"],scene["height"]
    layers=[layer(**obj) for obj in scene["layers"]]
    check(len({o["name"] for o in layers})==len(layers),"Duplicate names")
    check(all(type(v)==int and 32<=v<=4096 for v in (width,height)), "Canvas must be 32–4096 pixels")
    check(1 <= len(layers) <= 1000, "A scene needs 1 to 1,000 shapes")
    count = sum(len(o["d"]) for o in layers)
    check(count <= MAX_SCENE_CHARS,
          f"Scene has {count:,} path characters (limit {MAX_SCENE_CHARS:,})")
    return dict(width=width,height=height,layers=layers)

def rgb(c):
    return " ".join(fmt(int(c[i:i+2],16)/255) for i in (1,3,5))


def render(scene, *, editor=False):
    w,h = scene["width"],scene["height"]
    head = f'<svg xmlns="http://www.w3.org/2000/svg" width="{w}" height="{h}" viewBox="0 0 {w} {h}">'
    svg, proof = [head], [head]
    program_parts=[]
    eps = ["%!PS-Adobe-3.0 EPSF-3.0", f"%%BoundingBox: 0 0 {w} {h}", "%%LanguageLevel: 3",
           "%%EndComments", "gsave", f"0 {h} translate 1 -1 scale 0 0 {w} {h} rectclip",
           "1 setlinejoin 1 setlinecap"]
    # Keep geometry in paint order. Rebuild only the structural groups because
    # their transforms and inherited paint are already applied to each shape.
    active=[]
    used=set()
    group_names={g for obj in scene["layers"] for g in obj["groups"]}
    total=0
    for i,obj in enumerate(scene["layers"]):
        groups=obj["groups"]
        while active and active != groups[:len(active)]:
            active.pop()
            svg.append("</g>")
        for key in groups[len(active):]:
            check(key not in used, "Group IDs must be unique and shapes in each group contiguous")
            used.add(key)
            active.append(key)
            svg.append(f'<g id="{key}">')
        pen=Pen(obj["name"])
        parse_path(obj["d"],pen)
        check(len(pen.ops)>=2, "Empty shape")
        total+=len(pen.ops)
        check(total <= MAX_SCENE_OPS,
              f"Scene exceeds {MAX_SCENE_OPS:,} drawing operations at layer {pen.name}")
        name, fill, stroke, sw = (obj[k] for k in ("name","fill","stroke","width"))
        x,y,s = (fmt(obj[k]) for k in ("x","y","scale"))
        eps_start=len(eps)
        eps.extend(["gsave", f"{x} {y} translate {s} {s} scale", "newpath"])
        ops={"M":"moveto","L":"lineto","C":"curveto","Z":"closepath"}
        curve=[]
        for op, coords in pen.ops:
            values=" ".join(map(fmt,coords))
            curve.append(op+values)
            eps.append(values+" "+ops[op])
        if isinstance(fill,list):
            start,end=fill[4:]
            x1,y1,x2,y2=map(fmt,fill[:4])
            gradient_id=f"g{i}"
            while gradient_id in group_names:
                gradient_id+="_"
            grad=(f'<defs><linearGradient id="{gradient_id}" gradientUnits="userSpaceOnUse" x1="{x1}" y1="{y1}" x2="{x2}" y2="{y2}">'
                  f'<stop stop-color="{start}"/><stop offset="1" stop-color="{end}"/></linearGradient></defs>')
            svg.append(grad)
            proof.append(grad)
            fill=f"url(#{gradient_id})"
            eps.append(f"gsave clip newpath << /ShadingType 2 /ColorSpace /DeviceRGB /Coords [{x1} {y1} {x2} {y2}] "
                       f"/Function << /FunctionType 2 /Domain [0 1] /C0 [{rgb(start)}] /C1 [{rgb(end)}] /N 1 >> "
                       "/Extend [true true] >> shfill grestore")
        elif fill!="none":
            eps.append(rgb(fill)+" setrgbcolor gsave fill grestore")
        if stroke!="none" and sw:
            eps.append(f"{rgb(stroke)} setrgbcolor {fmt(sw)} setlinewidth stroke")
        eps.append("grestore")
        attrs=(f'transform="translate({x} {y}) scale({s})" fill="{fill}" stroke="{stroke}" '
               f'stroke-width="{fmt(sw)}" stroke-linecap="round" stroke-linejoin="round"')
        if obj["hidden"]:
            attrs+=' display="none"'
            del eps[eps_start:]
        else:
            proof.append(f'<path {attrs} d="{" ".join(curve)}"/>')
        path_id="shape-"+name
        while path_id in group_names:
            path_id="shape-"+path_id
        if editor:
            program_parts.append((len(svg),name))
        svg.append(f'<path id="{path_id}" {attrs} d="{obj["d"]}"/>')
    svg.extend("</g>" for _ in active)
    eps.extend(["grestore","showpage","%%EOF"])
    document="".join(svg)+"</svg>"
    if editor:
        for index,name in program_parts:
            svg[index]=re.sub(r'^<path id="[^"]+"', f'<path id="{name}"', svg[index])
        xml="".join(svg)+"</svg>"
    proof="".join(proof)+"</svg>"
    png=resvg_py.svg_to_bytes(svg_string=document, skip_system_fonts=True)
    result=dict(scene=scene, svg=document, proof=proof, eps="\n".join(eps)+"\n",
                png=base64.b64encode(png).decode("ascii"))
    if editor:
        result["program"]="print('''"+xml.replace("><",">\n<")+"''')"
    return result


if __name__=="__main__":
    sys.path.insert(0,str(Path(__file__).resolve().parent))
    from runner import execute
    try:
        data=json.load(sys.stdin)
        if "scene" in data:
            # Editor saves are data only. Serialize the edited SVG as reproducible Python.
            limit_parser()
            result=render(validate(data["scene"]), editor=True)
        else:
            svg=execute(data)
            if svg is None:
                print(json.dumps({"review": True}))
                sys.exit(0)
            limit_parser()
            result=render(validate(read_svg(svg)))
        print(json.dumps(result,allow_nan=False,separators=(",",":")))
    except (ValueError, ET.ParseError, KeyError, TypeError, IndexError) as exc:
        print(json.dumps({"error":str(exc)[:480] or "Invalid SVG"}))
    except RuntimeError:
        raise
    except Exception:
        print(json.dumps({"error":"Invalid vector geometry"}))
