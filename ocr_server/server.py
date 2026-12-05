"""Reads the name and set number from a photo of a Pokémon card. Called by src/api/scanner/index.php."""
import os
import re

import cv2
import numpy as np
from rapidocr import LangDet, LangRec, ModelType, OCRVersion, RapidOCR
from starlette.applications import Starlette
from starlette.exceptions import HTTPException
from starlette.responses import JSONResponse
from starlette.routing import Route

API_KEY = os.environ.get("API_KEY")

CARD_RATIO = 63 / 88    # width / height of a card, and of the photos
GUIDE_FILL = 0.94       # the green guide box's share of the photo, set by #scanner-camera::after in src/styles.css
WIDTH, HEIGHT = 1008, 1408  # size of the straightened card image
MARGIN = 0.08           # share of it left around the card on each side, in case the outline found is slightly too small

ocr = RapidOCR(params={
    "Global.log_level": "error",
    "Global.use_cls": False,
    "Det.ocr_version": OCRVersion.PPOCRV5,
    "Det.lang_type": LangDet.CH,
    "Det.model_type": ModelType.MOBILE,
    "Det.limit_type": "max",    # the default enlarges thin strips about 4x, which is slow
    "Det.limit_side_len": WIDTH,
    "Rec.ocr_version": OCRVersion.PPOCRV5,
    "Rec.lang_type": LangRec.EN,
    "Rec.model_type": ModelType.MOBILE,
    "EngineConfig.onnxruntime.intra_op_num_threads": 1,     # more threads use far more CPU and are no faster
})


def guide_corners(width, height):
    x, y = width * (1 - GUIDE_FILL) / 2, height * (1 - GUIDE_FILL) / 2
    return np.array([[x, y], [width - x, y], [width - x, height - y], [x, height - y]], np.float32)


def order_corners(quad):
    """Top left, top right, bottom right, bottom left."""
    quad = np.asarray(quad, np.float32).reshape(4, 2)
    center = quad.mean(axis=0)
    clockwise = quad[np.argsort(np.arctan2(quad[:, 1] - center[1], quad[:, 0] - center[0]))]
    return np.roll(clockwise, -int(np.argmin(clockwise.sum(axis=1))), axis=0)


def sharpen_corners(outline, corners):
    """A card's corners are rounded off, so find where its four straight edges would meet."""
    points = outline.reshape(-1, 2).astype(np.float32)
    edges = []
    for i in range(4):
        start, side = corners[i], corners[(i + 1) % 4] - corners[i]
        length = np.linalg.norm(side)
        ux, uy = side / length
        along = (points - start) @ np.array([ux, uy])
        away = np.abs((points - start) @ np.array([-uy, ux]))
        near = points[(along > 0.12 * length) & (along < 0.88 * length) & (away < 0.02 * length)]
        if len(near) < 8:
            return corners
        vx, vy, x, y = cv2.fitLine(near, cv2.DIST_HUBER, 0, 0.01, 0.01).ravel()
        edges.append(np.cross([x, y, 1], [x + vx, y + vy, 1]))
    meets = [np.cross(edges[i - 1], edges[i]) for i in range(4)]
    if any(abs(point[2]) < 1e-9 for point in meets):
        return corners
    return np.array([point[:2] / point[2] for point in meets], np.float32)


def find_card(photo):
    """The corners of the largest card-shaped outline near the guide box, or the guide box's if there is none."""
    scale = 900 / max(photo.shape[:2])
    small = cv2.GaussianBlur(cv2.resize(photo, None, fx=scale, fy=scale, interpolation=cv2.INTER_AREA), (5, 5), 0)
    height, width = small.shape[:2]
    guide = guide_corners(width, height)
    best, best_score = guide, 0
    # The card's edge may only stand out from the background in some of these channels
    channels = [
        *cv2.split(small),
        *cv2.split(cv2.cvtColor(small, cv2.COLOR_BGR2LAB)),
        cv2.cvtColor(small, cv2.COLOR_BGR2HSV)[:, :, 1],
    ]
    for channel in channels:
        for low, high in ((15, 45), (40, 120)):
            edges = cv2.morphologyEx(cv2.Canny(channel, low, high), cv2.MORPH_CLOSE, np.ones((5, 5), np.uint8))
            for outline in cv2.findContours(edges, cv2.RETR_LIST, cv2.CHAIN_APPROX_NONE)[0]:
                hull = cv2.convexHull(outline)
                area = cv2.contourArea(hull)
                x, y, w, h = cv2.boundingRect(hull)
                # Outlines spanning the photo from side to side are the photo's own edges
                if area < 0.08 * width * height or w >= width - 10 or h >= height - 10:
                    continue
                for tolerance in (0.02, 0.03, 0.04, 0.05):
                    quad = cv2.approxPolyDP(hull, tolerance * cv2.arcLength(hull, True), True)
                    if len(quad) <= 4:
                        break
                if len(quad) != 4:
                    continue
                quad = order_corners(sharpen_corners(outline, order_corners(quad)))
                if np.linalg.norm(quad - guide, axis=1).max() > 0.3 * width:
                    continue
                tl, tr, br, bl = quad
                ratio = (np.linalg.norm(tr - tl) + np.linalg.norm(br - bl)) / (np.linalg.norm(bl - tl) + np.linalg.norm(br - tr))
                ratio_error = abs(ratio / CARD_RATIO - 1)
                quad_area = cv2.contourArea(quad)
                fill = min(area, quad_area) / max(area, quad_area)
                score = quad_area * fill ** 4 * (1 - ratio_error)
                if fill > 0.93 and ratio_error < 0.18 and score > best_score:
                    best, best_score = quad, score
    return best / scale


def straighten(photo):
    x, y = WIDTH * MARGIN, HEIGHT * MARGIN
    target = np.array([[x, y], [WIDTH - x, y], [WIDTH - x, HEIGHT - y], [x, HEIGHT - y]], np.float32)
    matrix = cv2.getPerspectiveTransform(find_card(photo).astype(np.float32), target)
    return cv2.warpPerspective(photo, matrix, (WIDTH, HEIGHT), flags=cv2.INTER_CUBIC)


def read_lines(image):
    """Each line of text in the image, with its box's corners."""
    result = ocr(image)
    return [] if result.txts is None else list(zip(result.txts, result.boxes))


SUFFIXES = {"ex", "EX", "GX", "V", "VMAX", "VSTAR", "BREAK"}
NOT_NAME = re.compile(r"evolves\s+from\s+\S+|\bHP\s*\d*|\d+\s*HP\b|\bstage\s*[12]?\b|\bbasic(\s+pok[eé]mon)?\b", re.I)


def parse_name(text):
    """The words of a line that can be part of a card's name."""
    words = [re.sub(r"^[^A-Za-zÀ-ÿ]+|[^A-Za-zÀ-ÿ'.♀♂]+$", "", word) for word in NOT_NAME.sub(" ", text).split()]
    return [word for word in words if word in SUFFIXES or re.fullmatch(r"[A-ZÀ-Þ][A-Za-zÀ-ÿ'.♀♂-]+", word)]


def find_name(lines):
    """The tallest line that reads as a name, plus any suffix (V, VSTAR, ex...) printed beside it."""
    names, suffixes = [], []
    for text, box in lines:
        words = parse_name(text)
        # STAR and MAX are part of the VSTAR and VMAX logos, Pokémon of "Basic Pokémon" on old cards
        if words and not re.fullmatch(r"STAR|MAX|Pok[eé]mon", text):
            (suffixes if SUFFIXES.issuperset(words) else names).append((np.linalg.norm(box[3] - box[0]), words, box[:, 1]))
    if not names:
        return None
    _, words, ys = max(names, key=lambda name: name[0])
    # "Charizardex" => "Charizard ex"; Calyrex is the one Pokémon whose own name ends that way
    words = re.sub(r"(?<!Calyr)(?<=[a-z]{2})(ex|EX|GX|V|VMAX|VSTAR)$", r" \1", " ".join(words)).split()
    for _, suffix, suffix_ys in suffixes:
        if ys.min() < (suffix_ys.min() + suffix_ys.max()) / 2 < ys.max():
            words += suffix
    return " ".join(dict.fromkeys(words))


def find_set_number(lines):
    """Like 025/198 or TG01/TG30, with plain numbers padded to 3 digits as in src/includes/trade_options.php."""
    for text, _ in lines:
        match = re.search(r"([A-Z]{1,4})\d{1,3}\s*/\s*\1\d{1,3}", text)
        if match:
            return re.sub(r"\s", "", match[0])
        match = re.search(r"(\d{1,3})\s*/\s*(\d{1,3})", text)
        if match:
            return f"{int(match[1]):03}/{int(match[2]):03}"
    return None


# async without awaiting the OCR: photos are read one at a time, because the OCR engine isn't thread-safe
async def read(request):
    if API_KEY and request.headers.get("X-API-Key") != API_KEY:
        raise HTTPException(401, "Wrong API key.")
    data = np.frombuffer(await request.body(), np.uint8)
    photo = cv2.imdecode(data, cv2.IMREAD_COLOR) if data.size else None
    if photo is None:
        raise HTTPException(400, "The request body must be an image.")

    card = straighten(photo)
    top, bottom = card[:round(HEIGHT * 0.24)], card[round(HEIGHT * 0.78):]
    # The bottom is read as two overlapping halves, so old cards' long copyright line doesn't run into the set number
    halves = bottom[:, :round(WIDTH * 0.55)], bottom[:, round(WIDTH * 0.45):]
    return JSONResponse({
        "name": find_name(read_lines(top)),
        "set_number": find_set_number(read_lines(halves[0]) + read_lines(halves[1])),
    })


app = Starlette(routes=[Route("/read", read, methods=["POST"])])
