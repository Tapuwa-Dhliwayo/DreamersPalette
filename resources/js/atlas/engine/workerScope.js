// Engine modules attach to window.A9; inside a worker the global scope is `self`.
self.window = self;
