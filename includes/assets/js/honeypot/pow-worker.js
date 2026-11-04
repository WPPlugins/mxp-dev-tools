(() => {
  'use strict';

  function utf8Encode(value) {
    const bytes = [];
    for (let index = 0; index < value.length; index += 1) {
      let codePoint = value.charCodeAt(index);
      if (codePoint >= 0xd800 && codePoint <= 0xdbff) {
        const next = value.charCodeAt(index + 1);
        if (next >= 0xdc00 && next <= 0xdfff) {
          codePoint = 0x10000 + ((codePoint - 0xd800) << 10) + (next - 0xdc00);
          index += 1;
        } else {
          codePoint = 0xfffd;
        }
      } else if (codePoint >= 0xdc00 && codePoint <= 0xdfff) {
        codePoint = 0xfffd;
      }

      if (codePoint <= 0x7f) {
        bytes.push(codePoint);
      } else if (codePoint <= 0x7ff) {
        bytes.push(0xc0 | (codePoint >> 6), 0x80 | (codePoint & 0x3f));
      } else if (codePoint <= 0xffff) {
        bytes.push(
          0xe0 | (codePoint >> 12),
          0x80 | ((codePoint >> 6) & 0x3f),
          0x80 | (codePoint & 0x3f)
        );
      } else {
        bytes.push(
          0xf0 | (codePoint >> 18),
          0x80 | ((codePoint >> 12) & 0x3f),
          0x80 | ((codePoint >> 6) & 0x3f),
          0x80 | (codePoint & 0x3f)
        );
      }
    }
    return new Uint8Array(bytes);
  }

  function hasLeadingZeroBits(hash, difficulty) {
    const fullBytes = Math.floor(difficulty / 8);
    for (let index = 0; index < fullBytes; index += 1) {
      if (hash[index] !== 0) {
        return false;
      }
    }

    const remainingBits = difficulty % 8;
    if (remainingBits === 0) {
      return true;
    }
    const mask = (0xff << (8 - remainingBits)) & 0xff;
    return (hash[fullBytes] & mask) === 0;
  }

  self.addEventListener('message', async (event) => {
    const token = event.data && event.data.token;
    const difficulty = event.data && event.data.difficulty;
    const payloadHash = event.data && event.data.payloadHash;
    if (
      typeof token !== 'string' ||
      !Number.isInteger(difficulty) ||
      difficulty < 8 ||
      difficulty > 24 ||
      typeof payloadHash !== 'string' ||
      !/^[a-f0-9]{64}$/.test(payloadHash) ||
      !self.crypto ||
      !self.crypto.subtle
    ) {
      throw new Error('Invalid proof-of-work challenge.');
    }

    const tokenBytes = utf8Encode(token);
    const payloadHashBytes = new Uint8Array(32);
    for (let index = 0; index < payloadHashBytes.length; index += 1) {
      payloadHashBytes[index] = Number.parseInt(payloadHash.slice(index * 2, index * 2 + 2), 16);
    }
    const candidate = new Uint8Array(tokenBytes.length + payloadHashBytes.length + 4);
    const view = new DataView(candidate.buffer);
    candidate.set(tokenBytes);
    candidate.set(payloadHashBytes, tokenBytes.length);
    const counterOffset = tokenBytes.length + payloadHashBytes.length;

    for (let counter = 0; counter <= 2147483647; counter += 1) {
      view.setUint32(counterOffset, counter, false);
      const digest = new Uint8Array(await self.crypto.subtle.digest('SHA-256', candidate));
      if (hasLeadingZeroBits(digest, difficulty)) {
        self.postMessage({ counter });
        return;
      }
    }

    throw new Error('Proof-of-work counter space exhausted.');
  });
})();
