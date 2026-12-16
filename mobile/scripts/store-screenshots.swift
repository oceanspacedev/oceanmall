// Composes the store screenshots: brand background, Indonesian headline, raw app screenshot below it.
//
//   store/screenshots/captions.json      file name -> headline (one entry per screen, in upload order)
//   store/screenshots/raw/ios/*.png       raw simulator captures, 1320x2868 (iPhone 6.9")
//   store/screenshots/raw/android/*.png   raw emulator captures, 1080x1920 (Pixel_Small AVD)
//   store/screenshots/ios/*.png           output, 1320x2868, App Store Connect iPhone 6.9"
//   store/screenshots/android/*.png       output, 1080x1920, Google Play phone (9:16, max side <= 2x min side)
//
// Run from mobile/: npm run screenshots:compose  (macOS only: uses CoreGraphics/CoreText, no npm deps)
// Outputs are 24-bit RGB PNGs without alpha; App Store Connect rejects screenshots with transparency.
import AppKit
import Foundation

struct Target {
  let platform: String
  let width: Int
  let height: Int
}

let targets = [
  Target(platform: "ios", width: 1320, height: 2868),
  Target(platform: "android", width: 1080, height: 1920),
]

let blue = CGColor(srgbRed: 15 / 255, green: 102 / 255, blue: 224 / 255, alpha: 1) // #0f66e0
let navy = CGColor(srgbRed: 10 / 255, green: 42 / 255, blue: 107 / 255, alpha: 1) // #0a2a6b (om-navy)

let root = URL(fileURLWithPath: CommandLine.arguments.count > 1 ? CommandLine.arguments[1] : "store/screenshots")
let fm = FileManager.default

func fail(_ message: String) -> Never {
  FileHandle.standardError.write("store-screenshots: \(message)\n".data(using: .utf8)!)
  exit(1)
}

guard let captionData = try? Data(contentsOf: root.appendingPathComponent("captions.json")),
  let captions = try? JSONSerialization.jsonObject(with: captionData) as? [String: String]
else { fail("cannot read \(root.path)/captions.json") }

func loadImage(_ url: URL) -> CGImage? {
  guard let source = CGImageSourceCreateWithURL(url as CFURL, nil) else { return nil }
  return CGImageSourceCreateImageAtIndex(source, 0, nil)
}

func writePNG(_ image: CGImage, to url: URL) {
  guard let dest = CGImageDestinationCreateWithURL(url as CFURL, "public.png" as CFString, 1, nil) else {
    fail("cannot write \(url.path)")
  }
  CGImageDestinationAddImage(dest, image, nil)
  if !CGImageDestinationFinalize(dest) { fail("cannot write \(url.path)") }
}

func compose(raw: CGImage, headline: String, target: Target) -> CGImage {
  let w = CGFloat(target.width)
  let h = CGFloat(target.height)
  guard
    let ctx = CGContext(
      data: nil, width: target.width, height: target.height, bitsPerComponent: 8, bytesPerRow: 0,
      space: CGColorSpace(name: CGColorSpace.sRGB)!, bitmapInfo: CGImageAlphaInfo.noneSkipLast.rawValue)
  else { fail("cannot create canvas") }

  // Background: brand blue at the top fading to navy.
  let gradient = CGGradient(
    colorsSpace: CGColorSpace(name: CGColorSpace.sRGB), colors: [blue, navy] as CFArray, locations: [0, 1])!
  ctx.drawLinearGradient(gradient, start: CGPoint(x: 0, y: h), end: CGPoint(x: 0, y: 0), options: [])

  // Headline: white, bold, centred, up to two lines in the top band.
  let band = h * (target.platform == "ios" ? 0.2 : 0.21)
  let margin = w * 0.08
  let fontSize = w * 0.075
  let font = NSFont(name: "HelveticaNeue-Bold", size: fontSize) ?? NSFont.boldSystemFont(ofSize: fontSize)
  let paragraph = NSMutableParagraphStyle()
  paragraph.alignment = .center
  paragraph.lineHeightMultiple = 1.05
  let text = NSAttributedString(
    string: headline,
    attributes: [.font: font, .foregroundColor: NSColor.white, .paragraphStyle: paragraph])
  let textBox = text.boundingRect(
    with: CGSize(width: w - margin * 2, height: band), options: [.usesLineFragmentOrigin, .usesFontLeading])
  NSGraphicsContext.saveGraphicsState()
  NSGraphicsContext.current = NSGraphicsContext(cgContext: ctx, flipped: false)
  let textY = h - band + (band - textBox.height) / 2 - band * 0.05
  text.draw(
    with: CGRect(x: margin, y: textY, width: w - margin * 2, height: textBox.height),
    options: [.usesLineFragmentOrigin, .usesFontLeading])
  NSGraphicsContext.restoreGraphicsState()

  // Screenshot: scaled to fit below the headline, rounded corners, soft shadow.
  let available = CGSize(width: w - margin * 2, height: h - band - h * 0.035)
  let scale = min(available.width / CGFloat(raw.width), available.height / CGFloat(raw.height))
  let shot = CGSize(width: CGFloat(raw.width) * scale, height: CGFloat(raw.height) * scale)
  let frame = CGRect(x: (w - shot.width) / 2, y: h * 0.035, width: shot.width, height: shot.height)
  let radius = shot.width * 0.07
  let path = CGPath(roundedRect: frame, cornerWidth: radius, cornerHeight: radius, transform: nil)

  ctx.saveGState()
  ctx.setShadow(offset: CGSize(width: 0, height: -w * 0.01), blur: w * 0.04,
                color: CGColor(gray: 0, alpha: 0.45))
  ctx.addPath(path)
  ctx.setFillColor(navy)
  ctx.fillPath()
  ctx.restoreGState()

  ctx.saveGState()
  ctx.addPath(path)
  ctx.clip()
  ctx.interpolationQuality = .high
  ctx.draw(raw, in: frame)
  ctx.restoreGState()

  return ctx.makeImage()!
}

var written = 0
for target in targets {
  let rawDir = root.appendingPathComponent("raw/\(target.platform)")
  let outDir = root.appendingPathComponent(target.platform)
  guard let files = try? fm.contentsOfDirectory(atPath: rawDir.path) else { continue }
  try? fm.createDirectory(at: outDir, withIntermediateDirectories: true)
  for file in files.filter({ $0.hasSuffix(".png") }).sorted() {
    guard let headline = captions[file] else {
      print("skip \(target.platform)/\(file): no headline in captions.json")
      continue
    }
    guard let raw = loadImage(rawDir.appendingPathComponent(file)) else { fail("cannot read \(file)") }
    writePNG(compose(raw: raw, headline: headline, target: target), to: outDir.appendingPathComponent(file))
    print("\(target.platform)/\(file)  \(target.width)x\(target.height)  \"\(headline)\"")
    written += 1
  }
}
if written == 0 { fail("no raw screenshots found under \(root.path)/raw/{ios,android}") }
