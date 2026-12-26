export const first = 1,
  second = 2;

export var third = 3;

export const {
  fourth,
  nested: { fifth },
} = { fourth: 4, nested: { fifth: 5 } };
