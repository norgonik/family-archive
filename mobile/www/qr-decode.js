/* Offline QR Code Decoder (pure JS, no dependencies) - for Family Archive Mobile */
(function(global) {
  'use strict';

  // GF(256) with primitive polynomial 0x11D (285)
  var GF_EXP = new Uint8Array(512);
  var GF_LOG = new Uint8Array(256);
  (function initGF() {
    var x = 1;
    for (var i = 0; i < 255; i++) {
      GF_EXP[i] = x;
      GF_LOG[x] = i;
      x <<= 1;
      if (x & 0x100) x ^= 0x11D;
    }
    for (var i = 255; i < 512; i++) {
      GF_EXP[i] = GF_EXP[i - 255];
    }
  })();

  function gfMul(a, b) {
    if (a === 0 || b === 0) return 0;
    return GF_EXP[GF_LOG[a] + GF_LOG[b]];
  }

  function gfDiv(a, b) {
    if (a === 0) return 0;
    if (b === 0) throw new Error('GF div by zero');
    return GF_EXP[(GF_LOG[a] + 255 - GF_LOG[b]) % 255];
  }

  function rsDecode(data, numEcc) {
    var n = data.length;
    var syndromes = new Uint8Array(numEcc);
    var hasError = false;
    for (var i = 0; i < numEcc; i++) {
      var evalVal = 0;
      var x = GF_EXP[i];
      for (var j = 0; j < n; j++) {
        evalVal = gfMul(evalVal, x) ^ data[j];
      }
      syndromes[i] = evalVal;
      if (evalVal !== 0) hasError = true;
    }
    if (!hasError) return data.slice(0, n - numEcc);

    // Berlekamp-Massey
    var C = [1];
    var B = [1];
    var L = 0;
    var m = 1;
    var b = 1;
    for (var r = 0; r < numEcc; r++) {
      var d = syndromes[r];
      for (var i = 1; i <= L; i++) {
        if (i < C.length) d ^= gfMul(C[i], syndromes[r - i]);
      }
      if (d === 0) {
        m++;
      } else {
        var T = C.slice();
        var coef = gfDiv(d, b);
        while (C.length < B.length + m) C.push(0);
        for (var i = 0; i < B.length; i++) {
          C[i + m] ^= gfMul(coef, B[i]);
        }
        if (2 * L <= r) {
          L = r + 1 - L;
          B = T;
          b = d;
          m = 1;
        } else {
          m++;
        }
      }
    }

    var numErrors = C.length - 1;
    if (numErrors * 2 > numEcc || numErrors === 0) return null;

    // Chien search
    var errPos = [];
    for (var i = 0; i < n; i++) {
      var xInv = GF_EXP[(255 - i) % 255];
      var sum = 0;
      var xPow = 1;
      for (var j = 0; j < C.length; j++) {
        sum ^= gfMul(C[j], xPow);
        xPow = gfMul(xPow, xInv);
      }
      if (sum === 0) errPos.push(i);
    }
    if (errPos.length !== numErrors) return null;

    // Forney algorithm: Omega(x) = S(x) * C(x) mod x^numEcc
    var omega = new Uint8Array(numEcc);
    for (var i = 0; i < numEcc; i++) {
      var val = 0;
      for (var j = 0; j < C.length && j <= i; j++) {
        val ^= gfMul(C[j], syndromes[i - j]);
      }
      omega[i] = val;
    }

    var out = data.slice();
    for (var k = 0; k < errPos.length; k++) {
      var pos = errPos[k];
      var xInv = GF_EXP[(255 - pos) % 255];
      // Evaluate omega(xInv)
      var num = 0;
      var xPow = 1;
      for (var j = 0; j < numEcc; j++) {
        num ^= gfMul(omega[j], xPow);
        xPow = gfMul(xPow, xInv);
      }
      // Formal derivative of C at xInv (odd powers only in GF(2^m))
      var den = 0;
      xPow = 1;
      for (var j = 1; j < C.length; j += 2) {
        den ^= gfMul(C[j], xPow);
        xPow = gfMul(xPow, gfMul(xInv, xInv));
      }
      if (den === 0) return null;
      var errMag = gfDiv(num, den);
      var byteIdx = n - 1 - pos;
      if (byteIdx < 0 || byteIdx >= n) return null;
      out[byteIdx] ^= errMag;
    }

    // Re-verify syndromes
    for (var i = 0; i < numEcc; i++) {
      var evalVal = 0;
      var x = GF_EXP[i];
      for (var j = 0; j < n; j++) {
        evalVal = gfMul(evalVal, x) ^ out[j];
      }
      if (evalVal !== 0) return null;
    }
    return out.slice(0, n - numEcc);
  }

  // Format info table: [mask, ecLevel (0=M,1=L,2=H,3=Q as in QR spec bits)]
  // In QR spec, format bits (before XOR 0x5412): 2 bits EC (L=01, M=00, Q=11, H=10) + 3 bits mask
  var FORMAT_INFO_TABLE = [
    [0x5412, 0x00], [0x5125, 0x01], [0x5E7C, 0x02], [0x5B4B, 0x03],
    [0x45F9, 0x04], [0x40CE, 0x05], [0x4F97, 0x06], [0x4AA0, 0x07],
    [0x77C4, 0x08], [0x72F3, 0x09], [0x7DAA, 0x0A], [0x789D, 0x0B],
    [0x662F, 0x0C], [0x6318, 0x0D], [0x6C41, 0x0E], [0x6976, 0x0F],
    [0x1689, 0x10], [0x13BE, 0x11], [0x1CE7, 0x12], [0x19D0, 0x13],
    [0x0762, 0x14], [0x0255, 0x15], [0x0D0C, 0x16], [0x083B, 0x17],
    [0x355F, 0x18], [0x3068, 0x19], [0x3F31, 0x1A], [0x3A06, 0x1B],
    [0x24B4, 0x1C], [0x2183, 0x1D], [0x2EDA, 0x1E], [0x2BED, 0x1F]
  ];

  function popCount(n) {
    var c = 0;
    while (n) { n &= n - 1; c++; }
    return c;
  }

  function decodeFormatInfo(bitsA, bitsB) {
    var bestDist = 99;
    var bestData = -1;
    for (var i = 0; i < FORMAT_INFO_TABLE.length; i++) {
      var target = FORMAT_INFO_TABLE[i][0];
      var dA = popCount(bitsA ^ target);
      var dB = popCount(bitsB ^ target);
      var d = Math.min(dA, dB);
      if (d < bestDist) {
        bestDist = d;
        bestData = FORMAT_INFO_TABLE[i][1];
        if (d === 0) break;
      }
    }
    if (bestDist > 3 || bestData < 0) return null;
    return {
      ecBits: (bestData >> 3) & 3, // 1=L, 0=M, 3=Q, 2=H
      mask: bestData & 7
    };
  }

  // RS block definitions for versions 1..10
  // Each entry: [totalCodewords, ecPerBlock, [count1, data1], [count2, data2]?]
  // Indexed by ecBits: 1=L, 0=M, 3=Q, 2=H
  var RS_TABLE = {
    1: {
      1: [26, 7, [1, 19]],
      0: [26, 10, [1, 16]],
      3: [26, 13, [1, 13]],
      2: [26, 17, [1, 9]]
    },
    2: {
      1: [44, 10, [1, 34]],
      0: [44, 16, [1, 28]],
      3: [44, 22, [1, 22]],
      2: [44, 28, [1, 16]]
    },
    3: {
      1: [70, 15, [1, 55]],
      0: [70, 26, [1, 44]],
      3: [70, 18, [2, 17]],
      2: [70, 22, [2, 13]]
    },
    4: {
      1: [100, 20, [1, 80]],
      0: [100, 18, [2, 32]],
      3: [100, 26, [2, 24]],
      2: [100, 16, [4, 9]]
    },
    5: {
      1: [134, 26, [1, 108]],
      0: [134, 24, [2, 43]],
      3: [134, 18, [2, 15], [2, 16]],
      2: [134, 22, [2, 11], [2, 12]]
    },
    6: {
      1: [172, 18, [2, 68]],
      0: [172, 16, [4, 27]],
      3: [172, 24, [4, 19]],
      2: [172, 28, [4, 15]]
    },
    7: {
      1: [196, 20, [2, 78]],
      0: [196, 18, [4, 31]],
      3: [196, 18, [2, 14], [4, 15]],
      2: [196, 26, [4, 13], [1, 14]]
    },
    8: {
      1: [242, 24, [2, 97]],
      0: [242, 22, [2, 38], [2, 39]],
      3: [242, 22, [4, 18], [2, 19]],
      2: [242, 26, [4, 14], [2, 15]]
    },
    9: {
      1: [292, 30, [2, 116]],
      0: [292, 22, [3, 36], [2, 37]],
      3: [292, 20, [4, 16], [4, 17]],
      2: [292, 24, [4, 12], [4, 13]]
    },
    10: {
      1: [346, 18, [2, 68], [2, 69]],
      0: [346, 26, [4, 43], [1, 44]],
      3: [346, 24, [6, 19], [2, 20]],
      2: [346, 28, [6, 15], [2, 16]]
    }
  };

  var ALIGN_POS = {
    1: [],
    2: [6, 18],
    3: [6, 22],
    4: [6, 26],
    5: [6, 30],
    6: [6, 34],
    7: [6, 22, 38],
    8: [6, 24, 42],
    9: [6, 26, 46],
    10: [6, 28, 50]
  };

  function binarizeAdaptive(rgba, w, h) {
    var gray = new Uint8Array(w * h);
    var integral = new Int32Array(w * h);
    for (var y = 0; y < h; y++) {
      var rowSum = 0;
      var yOff = y * w;
      for (var x = 0; x < w; x++) {
        var idx = (yOff + x) * 4;
        var lum = (rgba[idx] * 77 + rgba[idx + 1] * 150 + rgba[idx + 2] * 29) >> 8;
        gray[yOff + x] = lum;
        rowSum += lum;
        integral[yOff + x] = (y > 0 ? integral[(y - 1) * w + x] : 0) + rowSum;
      }
    }
    var bin = new Uint8Array(w * h);
    var r = Math.max(8, Math.floor(Math.min(w, h) / 16));
    for (var y = 0; y < h; y++) {
      var y1 = Math.max(0, y - r);
      var y2 = Math.min(h - 1, y + r);
      var yOff = y * w;
      for (var x = 0; x < w; x++) {
        var x1 = Math.max(0, x - r);
        var x2 = Math.min(w - 1, x + r);
        var count = (x2 - x1 + 1) * (y2 - y1 + 1);
        var sum = integral[y2 * w + x2]
          - (y1 > 0 ? integral[(y1 - 1) * w + x2] : 0)
          - (x1 > 0 ? integral[y2 * w + (x1 - 1)] : 0)
          + (x1 > 0 && y1 > 0 ? integral[(y1 - 1) * w + (x1 - 1)] : 0);
        bin[yOff + x] = (gray[yOff + x] * count * 100 <= sum * 88) ? 1 : 0;
      }
    }
    return bin;
  }

  function checkRatio(counts) {
    var total = counts[0] + counts[1] + counts[2] + counts[3] + counts[4];
    if (total < 7) return false;
    var u = total / 7.0;
    var maxVar = u * 0.55;
    return Math.abs(u - counts[0]) < maxVar
      && Math.abs(u - counts[1]) < maxVar
      && Math.abs(3 * u - counts[2]) < 3 * maxVar
      && Math.abs(u - counts[3]) < maxVar
      && Math.abs(u - counts[4]) < maxVar;
  }

  function crossCheckVertical(bin, w, h, startY, cx, maxCount, originalTotal) {
    var counts = [0, 0, 0, 0, 0];
    var y = startY;
    while (y >= 0 && bin[y * w + cx] === 1) { counts[2]++; y--; }
    if (y < 0) return NaN;
    while (y >= 0 && bin[y * w + cx] === 0 && counts[1] <= maxCount) { counts[1]++; y--; }
    if (y < 0 || counts[1] > maxCount) return NaN;
    while (y >= 0 && bin[y * w + cx] === 1 && counts[0] <= maxCount) { counts[0]++; y--; }
    if (counts[0] > maxCount) return NaN;

    y = startY + 1;
    while (y < h && bin[y * w + cx] === 1) { counts[2]++; y++; }
    if (y >= h) return NaN;
    while (y < h && bin[y * w + cx] === 0 && counts[3] <= maxCount) { counts[3]++; y++; }
    if (y >= h || counts[3] > maxCount) return NaN;
    while (y < h && bin[y * w + cx] === 1 && counts[4] <= maxCount) { counts[4]++; y++; }
    if (counts[4] > maxCount) return NaN;

    var total = counts[0] + counts[1] + counts[2] + counts[3] + counts[4];
    if (5 * Math.abs(total - originalTotal) >= 2 * originalTotal) return NaN;
    if (!checkRatio(counts)) return NaN;
    return (y - counts[4] - counts[3]) - counts[2] / 2.0;
  }

  function crossCheckHorizontal(bin, w, h, startX, cy, maxCount, originalTotal) {
    var counts = [0, 0, 0, 0, 0];
    var x = startX;
    var row = cy * w;
    while (x >= 0 && bin[row + x] === 1) { counts[2]++; x--; }
    if (x < 0) return NaN;
    while (x >= 0 && bin[row + x] === 0 && counts[1] <= maxCount) { counts[1]++; x--; }
    if (x < 0 || counts[1] > maxCount) return NaN;
    while (x >= 0 && bin[row + x] === 1 && counts[0] <= maxCount) { counts[0]++; x--; }
    if (counts[0] > maxCount) return NaN;

    x = startX + 1;
    while (x < w && bin[row + x] === 1) { counts[2]++; x++; }
    if (x >= w) return NaN;
    while (x < w && bin[row + x] === 0 && counts[3] <= maxCount) { counts[3]++; x++; }
    if (x >= w || counts[3] > maxCount) return NaN;
    while (x < w && bin[row + x] === 1 && counts[4] <= maxCount) { counts[4]++; x++; }
    if (counts[4] > maxCount) return NaN;

    var total = counts[0] + counts[1] + counts[2] + counts[3] + counts[4];
    if (5 * Math.abs(total - originalTotal) >= 2 * originalTotal) return NaN;
    if (!checkRatio(counts)) return NaN;
    return (x - counts[4] - counts[3]) - counts[2] / 2.0;
  }

  function findFinderPatterns(bin, w, h) {
    var centers = [];
    var skip = Math.max(1, Math.floor(Math.min(w, h) / 220));
    for (var y = skip; y < h; y += skip) {
      var counts = [0, 0, 0, 0, 0];
      var state = 0;
      var row = y * w;
      for (var x = 0; x < w; x++) {
        if (bin[row + x] === 1) {
          if ((state & 1) === 1) state++;
          counts[state]++;
        } else {
          if ((state & 1) === 0) {
            if (state === 4) {
              if (checkRatio(counts)) {
                var total = counts[0] + counts[1] + counts[2] + counts[3] + counts[4];
                var cx = (x - counts[4] - counts[3]) - counts[2] / 2.0;
                var cy = crossCheckVertical(bin, w, h, y, Math.round(cx), counts[2], total);
                if (!isNaN(cy)) {
                  var cx2 = crossCheckHorizontal(bin, w, h, Math.round(cx), Math.round(cy), counts[2], total);
                  if (!isNaN(cx2)) {
                    var modSize = total / 7.0;
                    var merged = false;
                    for (var k = 0; k < centers.length; k++) {
                      var p = centers[k];
                      if (Math.abs(p.x - cx2) < modSize * 2 && Math.abs(p.y - cy) < modSize * 2 && Math.abs(p.mod - modSize) <= Math.max(1.5, modSize * 0.5)) {
                        p.x = (p.x * p.count + cx2) / (p.count + 1);
                        p.y = (p.y * p.count + cy) / (p.count + 1);
                        p.mod = (p.mod * p.count + modSize) / (p.count + 1);
                        p.count++;
                        merged = true;
                        break;
                      }
                    }
                    if (!merged) {
                      centers.push({ x: cx2, y: cy, mod: modSize, count: 1 });
                    }
                  }
                }
                state = 3;
                counts[0] = counts[2]; counts[1] = counts[3]; counts[2] = counts[4];
                counts[3] = 1; counts[4] = 0;
              } else {
                counts[0] = counts[2]; counts[1] = counts[3]; counts[2] = counts[4];
                counts[3] = 1; counts[4] = 0;
                state = 3;
              }
            } else {
              state++;
              counts[state]++;
            }
          } else {
            counts[state]++;
          }
        }
      }
      if (state === 4 && checkRatio(counts)) {
        var total = counts[0] + counts[1] + counts[2] + counts[3] + counts[4];
        var cx = (w - counts[4] - counts[3]) - counts[2] / 2.0;
        var cy = crossCheckVertical(bin, w, h, y, Math.round(cx), counts[2], total);
        if (!isNaN(cy)) {
          var cx2 = crossCheckHorizontal(bin, w, h, Math.round(cx), Math.round(cy), counts[2], total);
          if (!isNaN(cx2)) {
            var modSize = total / 7.0;
            centers.push({ x: cx2, y: cy, mod: modSize, count: 1 });
          }
        }
      }
    }
    centers.sort(function(a, b) { return b.count - a.count; });
    return centers;
  }

  function dist(a, b) {
    return Math.hypot(a.x - b.x, a.y - b.y);
  }

  function orderThreePatterns(p0, p1, p2) {
    var d01 = dist(p0, p1);
    var d12 = dist(p1, p2);
    var d02 = dist(p0, p2);
    var tl, a, b;
    if (d12 >= d01 && d12 >= d02) { tl = p0; a = p1; b = p2; }
    else if (d02 >= d01 && d02 >= d12) { tl = p1; a = p0; b = p2; }
    else { tl = p2; a = p0; b = p1; }
    // Cross product (a - tl) x (b - tl). In screen coords (y down),
    // TR is at (+dx, 0) and BL is at (0, +dy), so (TR-TL) x (BL-TL) > 0.
    var cross = (a.x - tl.x) * (b.y - tl.y) - (a.y - tl.y) * (b.x - tl.x);
    if (cross > 0) {
      return { tl: tl, tr: a, bl: b };
    } else {
      return { tl: tl, tr: b, bl: a };
    }
  }

  function findAlignmentPattern(bin, w, h, estX, estY, modSize) {
    var r = Math.max(4, Math.round(modSize * 4));
    var x0 = Math.max(0, Math.round(estX - r));
    var x1 = Math.min(w - 1, Math.round(estX + r));
    var y0 = Math.max(0, Math.round(estY - r));
    var y1 = Math.min(h - 1, Math.round(estY + r));
    var best = null;
    var bestScore = 999;
    for (var y = y0; y <= y1; y++) {
      var counts = [0, 0, 0];
      var state = 0;
      var row = y * w;
      for (var x = x0; x <= x1; x++) {
        var v = bin[row + x];
        if (v === 0) { // white
          if (state === 1) {
            counts[1]++;
          } else if (state === 2) {
            var tot = counts[0] + counts[1] + counts[2];
            var u = tot / 3.0;
            if (u >= modSize * 0.5 && u <= modSize * 1.8 &&
                Math.abs(counts[0] - u) < u * 0.6 &&
                Math.abs(counts[1] - u) < u * 0.6 &&
                Math.abs(counts[2] - u) < u * 0.6) {
              var cx = x - counts[2] - counts[1] / 2.0;
              var score = Math.hypot(cx - estX, y - estY);
              if (score < bestScore) {
                bestScore = score;
                best = { x: cx, y: y };
              }
            }
            state = 0; counts = [0, 0, 0];
          } else {
            counts[0]++;
          }
        } else { // black
          if (state === 0) { state = 1; counts[1] = 1; }
          else if (state === 1) { counts[1]++; }
          else { counts[2]++; }
        }
      }
    }
    return best;
  }

  // Solve 8x8 linear system for homography (src: qr coords -> dst: img coords)
  function solveLinear(A, b) {
    var n = b.length;
    for (var i = 0; i < n; i++) {
      var maxRow = i;
      for (var k = i + 1; k < n; k++) {
        if (Math.abs(A[k][i]) > Math.abs(A[maxRow][i])) maxRow = k;
      }
      var tmp = A[i]; A[i] = A[maxRow]; A[maxRow] = tmp;
      var t = b[i]; b[i] = b[maxRow]; b[maxRow] = t;
      if (Math.abs(A[i][i]) < 1e-10) return null;
      for (var k = i + 1; k < n; k++) {
        var c = -A[k][i] / A[i][i];
        for (var j = i; j < n; j++) {
          A[k][j] = (i === j) ? 0 : (A[k][j] + c * A[i][j]);
        }
        b[k] += c * b[i];
      }
    }
    var x = new Array(n);
    for (var i = n - 1; i >= 0; i--) {
      x[i] = b[i] / A[i][i];
      for (var k = i - 1; k >= 0; k--) b[k] -= A[k][i] * x[i];
    }
    return x;
  }

  function buildHomography(srcPts, dstPts) {
    var A = [];
    var b = [];
    for (var i = 0; i < 4; i++) {
      var sx = srcPts[i][0], sy = srcPts[i][1];
      var dx = dstPts[i][0], dy = dstPts[i][1];
      A.push([sx, sy, 1, 0, 0, 0, -dx * sx, -dx * sy]);
      b.push(dx);
      A.push([0, 0, 0, sx, sy, 1, -dy * sx, -dy * sy]);
      b.push(dy);
    }
    var h = solveLinear(A, b);
    if (!h) return null;
    return function(x, y) {
      var d = h[6] * x + h[7] * y + 1;
      return [
        (h[0] * x + h[1] * y + h[2]) / d,
        (h[3] * x + h[4] * y + h[5]) / d
      ];
    };
  }

  function isFunctionModule(r, c, dim, alignCoords) {
    if (r < 9 && c < 9) return true; // TL + format
    if (r < 9 && c >= dim - 8) return true; // TR + format
    if (r >= dim - 8 && c < 9) return true; // BL + format + dark module
    if (r === 6 || c === 6) return true; // Timing
    if (alignCoords && alignCoords.length > 0) {
      for (var i = 0; i < alignCoords.length; i++) {
        for (var j = 0; j < alignCoords.length; j++) {
          var ar = alignCoords[i], ac = alignCoords[j];
          if ((ar === 6 && ac === 6) || (ar === 6 && ac > dim - 10) || (ar > dim - 10 && ac === 6)) continue;
          if (Math.abs(r - ar) <= 2 && Math.abs(c - ac) <= 2) return true;
        }
      }
    }
    return false;
  }

  function getMaskBit(mask, r, c) {
    switch (mask) {
      case 0: return ((r + c) % 2) === 0;
      case 1: return (r % 2) === 0;
      case 2: return (c % 3) === 0;
      case 3: return ((r + c) % 3) === 0;
      case 4: return ((Math.floor(r / 2) + Math.floor(c / 3)) % 2) === 0;
      case 5: return (((r * c) % 2) + ((r * c) % 3)) === 0;
      case 6: return ((((r * c) % 2) + ((r * c) % 3)) % 2) === 0;
      case 7: return ((((r + c) % 2) + ((r * c) % 3)) % 2) === 0;
    }
    return false;
  }

  function readBitMatrixAndDecode(matrix, dim, version) {
    // Format bits A: around TL (0..14, MSB first)
    var bitsA = 0;
    for (var i = 0; i <= 5; i++) bitsA = (bitsA << 1) | matrix[8][i];
    bitsA = (bitsA << 1) | matrix[8][7];
    bitsA = (bitsA << 1) | matrix[8][8];
    bitsA = (bitsA << 1) | matrix[7][8];
    for (var i = 5; i >= 0; i--) bitsA = (bitsA << 1) | matrix[i][8];

    // Format bits B: around BL and TR
    var bitsB = 0;
    for (var i = dim - 1; i >= dim - 7; i--) bitsB = (bitsB << 1) | matrix[i][8];
    for (var i = dim - 8; i < dim; i++) bitsB = (bitsB << 1) | matrix[8][i];

    var fmt = decodeFormatInfo(bitsA, bitsB);
    if (!fmt) return null;

    var rsSpec = RS_TABLE[version] && RS_TABLE[version][fmt.ecBits];
    if (!rsSpec) return null;

    var totalBytes = rsSpec[0];
    var ecPerBlock = rsSpec[1];
    var alignCoords = ALIGN_POS[version] || [];

    // Read codewords in zig-zag
    var rawCodewords = new Uint8Array(totalBytes);
    var byteIdx = 0;
    var curByte = 0;
    var bitCount = 0;
    var readingUp = true;

    for (var col = dim - 1; col > 0; col -= 2) {
      if (col === 6) col--;
      for (var cnt = 0; cnt < dim; cnt++) {
        var r = readingUp ? (dim - 1 - cnt) : cnt;
        for (var offset = 0; offset < 2; offset++) {
          var c = col - offset;
          if (!isFunctionModule(r, c, dim, alignCoords)) {
            var bit = matrix[r][c] ^ (getMaskBit(fmt.mask, r, c) ? 1 : 0);
            curByte = (curByte << 1) | bit;
            bitCount++;
            if (bitCount === 8) {
              if (byteIdx < totalBytes) rawCodewords[byteIdx++] = curByte;
              curByte = 0;
              bitCount = 0;
            }
          }
        }
      }
      readingUp = !readingUp;
    }

    // Build blocks
    var blocks = [];
    for (var g = 2; g < rsSpec.length; g++) {
      var count = rsSpec[g][0];
      var dataLen = rsSpec[g][1];
      for (var k = 0; k < count; k++) {
        blocks.push({ dataLen: dataLen, full: new Uint8Array(dataLen + ecPerBlock) });
      }
    }

    var maxDataLen = 0;
    for (var i = 0; i < blocks.length; i++) {
      if (blocks[i].dataLen > maxDataLen) maxDataLen = blocks[i].dataLen;
    }

    var rawIdx = 0;
    for (var i = 0; i < maxDataLen; i++) {
      for (var b = 0; b < blocks.length; b++) {
        if (i < blocks[b].dataLen && rawIdx < totalBytes) {
          blocks[b].full[i] = rawCodewords[rawIdx++];
        }
      }
    }
    for (var i = 0; i < ecPerBlock; i++) {
      for (var b = 0; b < blocks.length; b++) {
        if (rawIdx < totalBytes) {
          blocks[b].full[blocks[b].dataLen + i] = rawCodewords[rawIdx++];
        }
      }
    }

    var dataBytes = [];
    for (var b = 0; b < blocks.length; b++) {
      var decodedBlock = rsDecode(blocks[b].full, ecPerBlock);
      if (!decodedBlock) return null;
      for (var j = 0; j < decodedBlock.length; j++) dataBytes.push(decodedBlock[j]);
    }

    return parseBitStream(new Uint8Array(dataBytes), version);
  }

  function BitReader(bytes) {
    this.bytes = bytes;
    this.byteOffset = 0;
    this.bitOffset = 0;
  }
  BitReader.prototype.available = function() {
    return (this.bytes.length - this.byteOffset) * 8 - this.bitOffset;
  };
  BitReader.prototype.readBits = function(n) {
    var result = 0;
    while (n > 0) {
      if (this.byteOffset >= this.bytes.length) return -1;
      var bitsLeft = 8 - this.bitOffset;
      var take = Math.min(n, bitsLeft);
      result <<= take;
      var shift = bitsLeft - take;
      result |= (this.bytes[this.byteOffset] >> shift) & ((1 << take) - 1);
      this.bitOffset += take;
      if (this.bitOffset === 8) {
        this.bitOffset = 0;
        this.byteOffset++;
      }
      n -= take;
    }
    return result;
  };

  function parseBitStream(bytes, version) {
    var br = new BitReader(bytes);
    var outBytes = [];
    var ALNUM = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ $%*+-./:';
    while (br.available() >= 4) {
      var mode = br.readBits(4);
      if (mode === 0 || mode === -1) break;
      if (mode === 4) { // Byte mode
        var lenBits = version < 10 ? 8 : 16;
        var count = br.readBits(lenBits);
        if (count < 0) break;
        for (var i = 0; i < count; i++) {
          var b = br.readBits(8);
          if (b < 0) break;
          outBytes.push(b);
        }
      } else if (mode === 2) { // Alphanumeric
        var lenBits = version < 10 ? 9 : 11;
        var count = br.readBits(lenBits);
        if (count < 0) break;
        var s = '';
        while (count >= 2) {
          var v = br.readBits(11);
          s += ALNUM[Math.floor(v / 45)] + ALNUM[v % 45];
          count -= 2;
        }
        if (count === 1) {
          var v = br.readBits(6);
          s += ALNUM[v];
        }
        for (var i = 0; i < s.length; i++) outBytes.push(s.charCodeAt(i));
      } else if (mode === 1) { // Numeric
        var lenBits = version < 10 ? 10 : 12;
        var count = br.readBits(lenBits);
        if (count < 0) break;
        var s = '';
        while (count >= 3) {
          var v = br.readBits(10);
          s += String(v).padStart(3, '0');
          count -= 3;
        }
        if (count === 2) s += String(br.readBits(7)).padStart(2, '0');
        else if (count === 1) s += String(br.readBits(4));
        for (var i = 0; i < s.length; i++) outBytes.push(s.charCodeAt(i));
      } else if (mode === 7) { // ECI
        var first = br.readBits(8);
        if ((first & 0x80) !== 0) {
          if ((first & 0xC0) === 0x80) br.readBits(8);
          else br.readBits(16);
        }
      } else {
        break;
      }
    }
    if (!outBytes.length) return null;
    try {
      return new TextDecoder('utf-8').decode(new Uint8Array(outBytes));
    } catch (_e) {
      var res = '';
      for (var i = 0; i < outBytes.length; i++) res += String.fromCharCode(outBytes[i]);
      return res;
    }
  }

  function decodeQrFromImageData(imageData) {
    if (!imageData || !imageData.data || !imageData.width || !imageData.height) return null;
    var w = imageData.width;
    var h = imageData.height;
    var bin = binarizeAdaptive(imageData.data, w, h);
    var centers = findFinderPatterns(bin, w, h);
    if (centers.length < 3) return null;

    var limit = Math.min(centers.length, 6);
    for (var i = 0; i < limit; i++) {
      for (var j = i + 1; j < limit; j++) {
        for (var k = j + 1; k < limit; k++) {
          var ord = orderThreePatterns(centers[i], centers[j], centers[k]);
          var mod = (ord.tl.mod + ord.tr.mod + ord.bl.mod) / 3.0;
          var dTop = dist(ord.tl, ord.tr);
          var dLeft = dist(ord.tl, ord.bl);
          var ratio = dTop / Math.max(1, dLeft);
          if (ratio < 0.65 || ratio > 1.55) continue;

          var estDim = Math.round(((dTop + dLeft) / (2 * mod)) + 7);
          var mod4 = estDim % 4;
          if (mod4 === 0) estDim++;
          else if (mod4 === 2) estDim--;
          else if (mod4 === 3) estDim += 2;
          var version = Math.round((estDim - 17) / 4);
          if (version < 1 || version > 10) continue;
          var dim = 17 + version * 4;

          var alignPt = null;
          if (version >= 2) {
            var estAx = ord.tr.x + ord.bl.x - ord.tl.x;
            var estAy = ord.tr.y + ord.bl.y - ord.tl.y;
            var ratioA = (dim - 7) / (dim - 7);
            // Alignment center is at (dim - 6.5, dim - 6.5), finder centers at 3.5 and dim-3.5
            var f = (dim - 10) / (dim - 7);
            estAx = ord.tl.x + f * (ord.tr.x - ord.tl.x + ord.bl.x - ord.tl.x);
            estAy = ord.tl.y + f * (ord.tr.y - ord.tl.y + ord.bl.y - ord.tl.y);
            alignPt = findAlignmentPattern(bin, w, h, estAx, estAy, mod);
          }

          var transform;
          if (alignPt) {
            transform = buildHomography(
              [[3.5, 3.5], [dim - 3.5, 3.5], [3.5, dim - 3.5], [dim - 6.5, dim - 6.5]],
              [[ord.tl.x, ord.tl.y], [ord.tr.x, ord.tr.y], [ord.bl.x, ord.bl.y], [alignPt.x, alignPt.y]]
            );
          } else {
            var pBR = { x: ord.tr.x + ord.bl.x - ord.tl.x, y: ord.tr.y + ord.bl.y - ord.tl.y };
            transform = buildHomography(
              [[3.5, 3.5], [dim - 3.5, 3.5], [3.5, dim - 3.5], [dim - 3.5, dim - 3.5]],
              [[ord.tl.x, ord.tl.y], [ord.tr.x, ord.tr.y], [ord.bl.x, ord.bl.y], [pBR.x, pBR.y]]
            );
          }
          if (!transform) continue;

          var matrix = new Array(dim);
          for (var r = 0; r < dim; r++) {
            var rowArr = new Uint8Array(dim);
            for (var c = 0; c < dim; c++) {
              var pt = transform(c + 0.5, r + 0.5);
              var ix = Math.round(pt[0]);
              var iy = Math.round(pt[1]);
              rowArr[c] = (ix >= 0 && ix < w && iy >= 0 && iy < h) ? bin[iy * w + ix] : 0;
            }
            matrix[r] = rowArr;
          }

          var res = readBitMatrixAndDecode(matrix, dim, version);
          if (res) return res;
        }
      }
    }
    return null;
  }

  global.FamilyArchiveQRDecode = {
    decodeImageData: decodeQrFromImageData
  };
})(typeof window !== 'undefined' ? window : globalThis);
