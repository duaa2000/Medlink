"""Put every MedLink screen into the iPhone template -> assets/phones/<name>.png (transparent).

Patient screens: the Android navigation bar at the bottom is removed (OS chrome, not app UI);
the top status bar sits under the Dynamic Island. Secretary screens get a header-coloured strip
under the island so it never covers header text; tall screens show their top part.
"""
import os

from PIL import Image, ImageDraw

HERE = os.path.dirname(os.path.abspath(__file__))
A = os.path.join(HERE, "assets")
ROOT = os.path.dirname(HERE)

BODY = (50, 60, 837, 1712)            # template body bounds
SCREEN = (75, 81, 813, 1688)          # display area
SCREEN_R = 128
ISLAND = (349, 110, 538, 172)

PATIENT = {f"p{i}": os.path.join(ROOT, "screen pateint", f"{i}.jpeg") for i in range(1, 10)}
SECRETARY = {
    "s_login": "login_screen.jpg", "s_home_empty": "home_screen.jpg", "s_home_list": "home_screen2.jpg",
    "s_home_current": "home_screen3.jpg", "s_add": "Add_patient.png", "s_table": "table_appointments.jpg",
    "s_postpone_day": "Postponing_appointments.png", "s_postpone_time": "Postponing_appointments22.png",
    "s_settings1": "setting1.jpg", "s_settings2": "setting2.jpg",
}
SECRETARY = {k: os.path.join(ROOT, "screen", v) for k, v in SECRETARY.items()}


def rmask(size, r):
    m = Image.new("L", size, 0)
    ImageDraw.Draw(m).rounded_rectangle((0, 0, size[0] - 1, size[1] - 1), radius=r, fill=255)
    return m


def fit_screen(im, sw, sh, top_strip, bottom_fill):
    w, h = im.size
    big = im.resize((sw, round(h * sw / w)), Image.LANCZOS)
    if top_strip:
        strip = big.crop((0, 0, sw, 1)).resize((sw, top_strip))
        c = Image.new("RGB", (sw, big.height + top_strip))
        c.paste(strip, (0, 0)); c.paste(big, (0, top_strip))
        big = c
    if big.height < sh:
        c = Image.new("RGB", (sw, sh), bottom_fill)
        c.paste(big, (0, 0))
        big = c
    return big.crop((0, 0, sw, sh))


def main():
    front = Image.open(os.path.join(A, "iphone_front.webp")).convert("RGBA")
    sw, sh = SCREEN[2] - SCREEN[0], SCREEN[3] - SCREEN[1]
    mask = rmask((sw, sh), SCREEN_R)
    island = front.crop(ISLAND)
    island.putalpha(rmask(island.size, island.size[1] // 2))
    strip_h = ISLAND[3] - SCREEN[1] + 12
    out = os.path.join(A, "phones")
    os.makedirs(out, exist_ok=True)
    jobs = []
    for k, p in PATIENT.items():
        im = Image.open(p).convert("RGB")
        nav = round(im.height * 62 / 1079)                   # Android navigation bar
        im = im.crop((0, 0, im.width, im.height - nav))
        jobs.append((k, im, 0, im.getpixel((im.width // 2, im.height - 4))))
    for k, p in SECRETARY.items():
        im = Image.open(p).convert("RGB")
        if im.getpixel((0, im.height // 2)) == (0, 0, 0):
            im = im.crop((1, 1, im.width - 1, im.height - 1))   # 1px export border
        jobs.append((k, im, strip_h, (239, 255, 254)))
    for k, im, strip, fill in jobs:
        scr = fit_screen(im, sw, sh, strip, fill)
        ph = front.copy()
        ph.paste(scr, SCREEN[:2], mask)
        ph.alpha_composite(island, ISLAND[:2])
        ph = ph.crop(BODY)
        ph.save(os.path.join(out, f"{k}.png"))
        print(k)


if __name__ == "__main__":
    main()
